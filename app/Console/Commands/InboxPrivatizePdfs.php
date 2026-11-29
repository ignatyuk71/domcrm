<?php

namespace App\Console\Commands;

use App\Services\Meta\InboxReceiptStorage;
use DirectoryIterator;
use Illuminate\Console\Command;

class InboxPrivatizePdfs extends Command
{
    protected $signature = 'inbox:privatize-pdfs
        {--check : Лише перевірити, чи лишилися PDF у публічному сховищі}';

    protected $description = 'Перенести PDF-квитанції переписок у приватне сховище';

    public function handle(InboxReceiptStorage $storage): int
    {
        $public = public_path('inbox-media');
        if (!is_dir($public)) {
            if (file_exists($public) || is_link($public)) {
                $this->error('Публічний каталог вкладень недоступний.');

                return self::FAILURE;
            }

            $this->info('Публічних PDF: 0.');

            return self::SUCCESS;
        }

        $public = realpath($public);
        if ($public === false || !is_readable($public)) {
            $this->error('Публічний каталог вкладень недоступний.');

            return self::FAILURE;
        }

        $found = 0;
        $results = ['moved' => 0, 'conflicts' => 0, 'failed' => 0];
        $check = $this->option('check');
        $private = null;

        foreach (new DirectoryIterator($public) as $entry) {
            if ($entry->isDot() || strtolower($entry->getExtension()) !== 'pdf') {
                continue;
            }

            $found++;
            if ($check) {
                continue;
            }

            $private ??= $storage->privateDirectory(create: true);
            $filename = $storage->filename('inbox-media/' . $entry->getFilename());
            if ($private === null || $filename === null || $entry->isLink() || !$entry->isFile()) {
                $results['failed']++;

                continue;
            }

            $results[$this->move($entry->getPathname(), $private . '/' . $filename, $storage)]++;
        }

        if ($check) {
            $this->info("Публічних PDF: {$found}.");

            return $found === 0 ? self::SUCCESS : self::FAILURE;
        }

        $this->info(sprintf(
            'Перенесено PDF: %d. Конфліктів імен: %d. Інших помилок: %d.',
            $results['moved'], $results['conflicts'], $results['failed'],
        ));

        return $results['conflicts'] === 0 && $results['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function move(string $source, string $destination, InboxReceiptStorage $storage): string
    {
        clearstatcache(true, $source);
        $initial = @lstat($source);
        if ($initial === false || is_link($source) || !is_file($source)) {
            return 'failed';
        }

        clearstatcache(true, $destination);
        if (!file_exists($destination) && !is_link($destination)
            && !$this->publishCopy($source, $destination, $initial['mtime'], $storage)) {
            return 'failed';
        }

        if (!$storage->sameContents($source, $destination)) {
            return 'conflicts';
        }

        clearstatcache(true, $source);
        $current = @lstat($source);
        foreach (['dev', 'ino', 'size', 'mtime', 'ctime'] as $key) {
            if ($current === false || $current[$key] !== $initial[$key]) {
                return 'failed';
            }
        }

        return @unlink($source) ? 'moved' : 'failed';
    }

    private function publishCopy(
        string $source,
        string $destination,
        int $modifiedAt,
        InboxReceiptStorage $storage,
    ): bool {
        $directory = dirname($destination);
        $temporary = @tempnam($directory, '.receipt-');
        if ($temporary === false) {
            return false;
        }

        try {
            if (dirname($temporary) !== $directory
                || !@copy($source, $temporary)
                || !@chmod($temporary, 0660)
                || !@touch($temporary, $modifiedAt)
                || !$storage->sameContents($source, $temporary)) {
                return false;
            }

            // Готова копія з'являється атомарно, без перезапису однойменного файла.
            return @link($temporary, $destination);
        } finally {
            @unlink($temporary);
        }
    }
}
