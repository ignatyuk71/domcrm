<?php

namespace App\Services\Meta;

use Illuminate\Support\Str;

class InboxReceiptStorage
{
    public function reference(array $attachment): ?string
    {
        $local = $attachment['local'] ?? null;
        if (is_string($local)) {
            $local = str_starts_with($local, '/') ? substr($local, 1) : $local;
            if ($this->filename($local) !== null) {
                return $local;
            }
        }

        $url = $attachment['url'] ?? null;
        if (!is_string($url)) {
            return null;
        }

        $parts = parse_url($url);
        $app = parse_url((string) config('app.url'));
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)
            || $scheme !== strtolower($app['scheme'] ?? '')
            || !isset($parts['host'], $app['host'])
            || strcasecmp($parts['host'], $app['host']) !== 0
            || isset($parts['user'])
            || isset($parts['pass'])
            || ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)) !== ($app['port'] ?? ($scheme === 'https' ? 443 : 80))) {
            return null;
        }

        $basePath = rtrim($app['path'] ?? '', '/') . '/';
        $urlPath = $parts['path'] ?? '';
        if (!str_starts_with($urlPath, $basePath)) {
            return null;
        }

        $logical = substr($urlPath, strlen($basePath));

        return $this->filename($logical) === null ? null : $logical;
    }

    public function isPdfAttachment(array $attachment): bool
    {
        if ($this->reference($attachment) !== null) {
            return true;
        }

        foreach (['type', 'mime_type', 'content_type', 'mime'] as $key) {
            $value = $attachment[$key] ?? null;
            if (is_string($value) && in_array(strtolower(trim(explode(';', $value, 2)[0])), ['application/pdf', 'application/x-pdf', 'pdf'], true)) {
                return true;
            }
        }

        foreach (['local', 'url', 'name', 'filename'] as $key) {
            $value = $attachment[$key] ?? null;
            $path = is_string($value) ? parse_url($value, PHP_URL_PATH) : null;
            if (is_string($path) && str_ends_with(strtolower(rawurldecode($path)), '.pdf')) {
                return true;
            }
        }

        return false;
    }

    public function filename(string $logical): ?string
    {
        return preg_match('~\Ainbox-media/([A-Za-z0-9_-]{1,251}\.(?i:pdf))\z~', $logical, $matches) === 1
            ? $matches[1]
            : null;
    }

    public function path(string $logical, bool $allowLegacy = false): ?string
    {
        $filename = $this->filename($logical);
        if ($filename === null) {
            return null;
        }

        $legacyDirectory = realpath(public_path('inbox-media'));
        $legacy = $legacyDirectory === false ? null : $legacyDirectory . '/' . $filename;
        $privateDirectory = $this->privateDirectory();
        $private = $privateDirectory === null ? null : $privateDirectory . '/' . $filename;

        if ($private !== null && $this->regularFile($private)) {
            // За колізії імен не показуємо файл, поки перенесення не підтвердить, що копії збігаються.
            if ($legacy !== null && (@lstat($legacy) !== false) && !$this->sameContents($legacy, $private)) {
                return null;
            }

            return $private;
        }
        if ($private !== null && (file_exists($private) || is_link($private))) {
            return null;
        }

        if (!$allowLegacy || $legacy === null) {
            return null;
        }
        if ($this->regularFile($legacy)) {
            return $legacy;
        }

        // Файл міг переміститися між двома перевірками.
        $privateDirectory = $this->privateDirectory();
        $private = $privateDirectory === null ? null : $privateDirectory . '/' . $filename;

        return $private !== null && $this->regularFile($private) ? $private : null;
    }

    public function privateDirectory(bool $create = false): ?string
    {
        $root = realpath(storage_path());
        if ($root === false) {
            return null;
        }

        $app = $root . '/app';
        $private = $app . '/private';
        $directory = $private . '/inbox-receipts';
        if (is_link($app) || is_link($private) || is_link($directory)) {
            return null;
        }
        if ($create && !is_dir($directory)) {
            @mkdir($directory, 0770, true);
        }

        return is_dir($directory) && realpath($directory) === $directory ? $directory : null;
    }

    public function store(string $body): ?array
    {
        $directory = $this->privateDirectory(create: true);
        if ($directory === null) {
            return null;
        }

        // Логічний шлях залишається таким самим у повідомленнях і після перенесення.
        $filename = Str::random(28) . '.pdf';
        $path = $directory . '/' . $filename;
        $file = @fopen($path, 'xb');
        if ($file === false) {
            return null;
        }

        $written = @fwrite($file, $body);
        $closed = @fclose($file);
        if ($written !== strlen($body) || !$closed) {
            @unlink($path);

            return null;
        }

        return ['local' => 'inbox-media/' . $filename];
    }

    public function sameContents(string $left, string $right): bool
    {
        if (!$this->regularFile($left) || !$this->regularFile($right) || filesize($left) !== filesize($right)) {
            return false;
        }

        $hash = @hash_file('sha256', $left);

        return is_string($hash) && $hash === @hash_file('sha256', $right);
    }

    private function regularFile(string $path): bool
    {
        clearstatcache(true, $path);

        return !is_link($path) && is_file($path) && is_readable($path) && realpath($path) === $path;
    }
}
