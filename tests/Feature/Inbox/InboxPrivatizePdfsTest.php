<?php

namespace Tests\Feature\Inbox;

use App\Services\Meta\InboxReceiptStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class InboxPrivatizePdfsTest extends TestCase
{
    private const PDF = "%PDF-1.4\nКвитанція\n%%EOF";

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/domcrm-receipt-' . Str::uuid();
        File::ensureDirectoryExists($this->root . '/public/inbox-media');
        File::ensureDirectoryExists($this->root . '/storage');
        $this->app->usePublicPath($this->root . '/public');
        $this->app->useStoragePath($this->root . '/storage');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_migration_preserves_old_reference_and_is_idempotent(): void
    {
        $storage = app(InboxReceiptStorage::class);
        $reference = 'inbox-media/old-receipt.pdf';
        $publicFile = public_path($reference);
        $photo = public_path('inbox-media/old-photo.jpg');
        file_put_contents($publicFile, self::PDF);
        file_put_contents($photo, 'зображення');
        touch($publicFile, now()->subDays(120)->getTimestamp());
        touch($photo, now()->subDays(120)->getTimestamp());

        $this->artisan('inbox:prune-media')->assertSuccessful();
        $this->assertFileExists($publicFile);
        $this->assertFileDoesNotExist($photo);
        $this->assertNull($storage->path($reference));
        $this->assertSame(realpath($publicFile), $storage->path($reference, allowLegacy: true));
        $this->artisan('inbox:privatize-pdfs --check')->expectsOutput('Публічних PDF: 1.')->assertFailed();

        $this->artisan('inbox:privatize-pdfs')->expectsOutputToContain('Перенесено PDF: 1.')->assertSuccessful();
        $this->assertFileDoesNotExist($publicFile);
        $privateFile = $storage->path($reference);
        $this->assertSame(self::PDF, file_get_contents($privateFile));
        $this->assertSame($privateFile, $storage->path($reference, allowLegacy: true));

        $this->artisan('inbox:privatize-pdfs')->expectsOutputToContain('Перенесено PDF: 0.')->assertSuccessful();
        $this->artisan('inbox:privatize-pdfs --check')->expectsOutput('Публічних PDF: 0.')->assertSuccessful();
        $this->assertSame(self::PDF, file_get_contents($privateFile));
    }

    public function test_migration_reconciles_identical_copies_and_preserves_conflicting_copies(): void
    {
        $storage = app(InboxReceiptStorage::class);
        $private = $storage->privateDirectory(create: true);
        file_put_contents($private . '/duplicate.pdf', self::PDF);
        file_put_contents($private . '/conflict.pdf', self::PDF);
        file_put_contents(public_path('inbox-media/duplicate.pdf'), self::PDF);
        $conflict = str_replace('1.4', '1.5', self::PDF);
        file_put_contents(public_path('inbox-media/conflict.pdf'), $conflict);

        $this->artisan('inbox:privatize-pdfs')
            ->expectsOutput('Перенесено PDF: 1. Конфліктів імен: 1. Інших помилок: 0.')
            ->assertFailed();

        $this->assertFileDoesNotExist(public_path('inbox-media/duplicate.pdf'));
        $this->assertSame(self::PDF, file_get_contents($private . '/duplicate.pdf'));
        $this->assertSame(self::PDF, file_get_contents($private . '/conflict.pdf'));
        $this->assertSame($conflict, file_get_contents(public_path('inbox-media/conflict.pdf')));
        $this->assertNull($storage->path('inbox-media/conflict.pdf', allowLegacy: true));
    }

    public function test_pdf_resolution_rejects_external_origins_and_symbolic_links(): void
    {
        config(['app.url' => 'https://crm.example']);
        $storage = app(InboxReceiptStorage::class);
        file_put_contents(public_path('outside.pdf'), self::PDF);
        symlink(public_path('outside.pdf'), public_path('inbox-media/linked.pdf'));

        $this->assertSame('inbox-media/receipt.pdf', $storage->reference(['url' => 'https://crm.example:443/inbox-media/receipt.pdf?v=1']));
        $this->assertNull($storage->reference(['url' => 'https://agent@crm.example/inbox-media/receipt.pdf']));
        $this->assertNull($storage->reference(['url' => 'https://crm.example:444/inbox-media/receipt.pdf']));
        $this->assertNull($storage->reference(['local' => 'inbox-media/../outside.pdf']));
        $this->assertNull($storage->path('inbox-media/linked.pdf', allowLegacy: true));

        $this->artisan('inbox:privatize-pdfs')->assertFailed();
        $this->assertSame(self::PDF, file_get_contents(public_path('outside.pdf')));
        $this->assertTrue(is_link(public_path('inbox-media/linked.pdf')));
    }
}
