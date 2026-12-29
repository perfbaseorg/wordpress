<?php

namespace Perfbase\WordPress\Buffer;

if (!defined('ABSPATH')) {
    exit;
}

// Plain file functions: WP_Filesystem asks for FTP credentials on some hosts, and cannot rename atomically.
// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * One file per trace: a JSON header line, then the payload. Each site has its
 * own folder, `site-<id>`, in the folder the developer gives.
 *
 * The name starts with the time in microseconds. A run claims a file by
 * renaming it to `<name>.claim-<until>-<token>`, which only one run can do.
 */
class FileBuffer extends TraceBuffer
{
    private const NAME = '/^((\d{16})-[0-9a-f-]+\.trace)(?:\.claim-(\d+)-(\w+))?$/';

    private string $directory;

    public function __construct(array $config)
    {
        parent::__construct($config);

        // Taken now: the site may be switched later in the request.
        $this->directory = rtrim((string) ($config['buffer_path'] ?? ''), '/\\') . '/site-' . get_current_blog_id();
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Why a folder cannot hold traces, or null when it can. Traces hold IP
     * addresses and URLs, so the web server must not be able to serve them.
     */
    public static function pathProblem(string $path): ?string
    {
        if ($path === '') {
            return 'sending mode "file" needs a folder outside the web folder (PERFBASE_BUFFER_PATH).';
        }

        $path = str_replace('\\', '/', $path);

        if (preg_match('#^(/|[A-Za-z]:/)#', $path) !== 1 || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
            return 'the trace folder must be a full path, without "..".';
        }

        // Both as written and with links followed: either one can be served.
        $candidates = [self::trimmed($path), self::resolved($path)];

        foreach (self::webFolders() as $root) {
            foreach ([self::trimmed($root), self::resolved($root)] as $folder) {
                foreach ($candidates as $candidate) {
                    if (strpos($candidate . '/', $folder . '/') === 0) {
                        return 'the trace folder is inside the web folder, choose one outside it.';
                    }
                }
            }
        }

        return null;
    }

    /**
     * Every folder whose files a web server may serve.
     *
     * @return array<int, string>
     */
    private static function webFolders(): array
    {
        $wordpress = self::trimmed(ABSPATH);
        $folders = [$wordpress];

        foreach (['WP_CONTENT_DIR', 'WP_PLUGIN_DIR'] as $constant) {
            if (defined($constant)) {
                $folders[] = (string) constant($constant);
            }
        }

        $uploads = wp_get_upload_dir();
        $folders[] = (string) ($uploads['basedir'] ?? '');

        if (isset($_SERVER['DOCUMENT_ROOT'])) {
            $folders[] = sanitize_text_field(wp_unslash($_SERVER['DOCUMENT_ROOT']));
        }

        // WordPress in a folder of its own: the parent is served too.
        $parent = dirname($wordpress);
        $index = $parent . '/index.php';
        $servedFromParent = @is_file($index) && strpos((string) @file_get_contents($index), 'wp-blog-header') !== false;

        // Layouts such as Bedrock: WordPress and the content folder side by side.
        if (defined('WP_CONTENT_DIR') && dirname(self::trimmed((string) constant('WP_CONTENT_DIR'))) === $parent) {
            $servedFromParent = true;
        }

        if ($servedFromParent) {
            $folders[] = $parent;
        }

        // An unset or "/" root would refuse every folder.
        return array_values(array_filter($folders, static function (string $folder): bool {
            return self::trimmed($folder) !== '';
        }));
    }

    private static function trimmed(string $path): string
    {
        $path = (string) preg_replace('#(?<!^)/+#', '/', str_replace('\\', '/', $path));

        return rtrim(str_replace('/./', '/', $path), '/');
    }

    /** Links followed, as far as the folder exists. */
    private static function resolved(string $path): string
    {
        $path = self::trimmed($path);
        $rest = '';

        while ($path !== '' && $path !== dirname($path)) {
            $real = @realpath($path);
            if ($real !== false) {
                return self::trimmed($real) . $rest;
            }
            $rest = '/' . basename($path) . $rest;
            $path = dirname($path);
        }

        return $path . $rest;
    }

    protected function write(array $header, string $payload): void
    {
        $this->createDirectory();

        $data = wp_json_encode($header + ['s' => strlen($payload)]) . "\n" . $payload;
        $temporary = $this->directory . '/' . $header['id'] . '.tmp';
        $name = number_format(microtime(true), 6, '', '') . '-' . $header['id'] . '.trace';

        try {
            if (@file_put_contents($temporary, $data) !== strlen($data)) {
                throw new BufferException('Short write');
            }
            if (!@chmod($temporary, 0600) || !@rename($temporary, $this->directory . '/' . $name)) {
                throw new BufferException('Cannot finish the file');
            }
        } finally {
            // Still there only if something above failed.
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    protected function bytesKey(): string
    {
        // Each server has its own files.
        return 'perfbase_bytes_' . md5($this->directory . gethostname());
    }

    public function count(): int
    {
        return count($this->files());
    }

    public function bytes(): int
    {
        $bytes = 0;
        foreach (array_keys($this->files()) as $path) {
            // Another run may have taken it in the meantime.
            $bytes += (int) @filesize($path);
        }

        return $bytes;
    }

    public function newest(): ?string
    {
        $paths = array_keys($this->files());
        $path = end($paths);
        $content = $path === false ? false : @file_get_contents($path);
        $header = $content === false ? false : strpos($content, "\n");

        if ($content === false || $header === false) {
            return null;
        }

        return (string) substr($content, $header + 1);
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $traces = [];
        $damaged = 0;
        $bytes = self::BODY_BYTES;
        $claimed = 0;

        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token || $file['until'] > $now) {
                continue;
            }

            // The file's size, a little more than its payload's.
            $bytes += self::bytesInRequest((int) @filesize($path));
            if ($claimed === self::BATCH_TRACES || ($claimed > 0 && $bytes > self::BATCH_BYTES)) {
                break;
            }

            $mine = $this->directory . '/' . $file['name'] . '.claim-' . ($now + self::CLAIM_SECONDS) . '-' . $token;
            if (!@rename($path, $mine)) {
                continue;
            }
            $claimed++;

            $handle = @fopen($mine, 'rb');
            if ($handle === false) {
                continue; // Unreadable is not damaged: leave it.
            }

            // Read in two parts, so that the payload is in memory once.
            $header = json_decode((string) fgets($handle), true);
            $payload = (string) stream_get_contents($handle);
            fclose($handle);

            if (
                !is_array($header)
                || !is_string($header['id'] ?? null)
                || !is_int($header['w'] ?? null)
                || !is_string($header['v'] ?? null)
                || !is_string($header['t'] ?? null)
                || $payload === ''
                || ($header['s'] ?? null) !== strlen($payload)
                || self::header($header) === null
            ) {
                @unlink($mine);
                $damaged++;
                continue;
            }

            $traces[] = ['key' => $mine, 'payload' => $payload] + $header;
        }

        return $claimed === 0 ? null : ['traces' => $traces, 'damaged' => $damaged];
    }

    public function release(string $token): void
    {
        foreach ($this->files() as $path => $file) {
            if ($file['token'] === $token) {
                @rename($path, $this->directory . '/' . $file['name']);
            }
        }
    }

    public function delete(array $keys): void
    {
        foreach ($keys as $path) {
            @unlink((string) $path);
        }
    }

    public function expire(int $before): int
    {
        $expired = 0;
        foreach ($this->files() as $path => $file) {
            if ($file['until'] <= time() && $file['time'] < $before && @unlink($path)) {
                $expired++;
            }
        }

        // Left behind by a process that was killed while writing.
        foreach ($this->temporaryFiles() as $path) {
            if ((int) @filemtime($path) < time() - 3600) {
                @unlink($path);
            }
        }

        return $expired;
    }

    public function clear(): int
    {
        $cleared = 0;
        foreach (array_keys($this->files()) as $path) {
            $cleared += @unlink($path) ? 1 : 0;
        }
        foreach ($this->temporaryFiles() as $path) {
            @unlink($path);
        }

        return $cleared;
    }

    /** Delete the traces and this site's folder, when the site or the plugin goes. */
    public function remove(): void
    {
        if (is_dir($this->directory)) {
            $this->clear();
            @unlink($this->directory . '/.gitignore');
            @rmdir($this->directory);
        }
    }

    private function createDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        // Another request may create it at the same moment.
        if (!@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new BufferException('Cannot create the trace folder');
        }

        @chmod($this->directory, 0700);
        @file_put_contents($this->directory . '/.gitignore', "*\n");
    }

    /**
     * Waiting traces, oldest first, keyed by path.
     *
     * @return array<string, array{name: string, time: int, until: int, token: string}>
     */
    private function files(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }

        $names = @scandir($this->directory);
        if ($names === false) {
            throw new BufferException('Cannot read the trace folder. Run `wp perfbase sync` as the user of your site.');
        }

        $files = [];
        foreach ($names as $name) {
            if (preg_match(self::NAME, $name, $match) === 1) {
                $files[$this->directory . '/' . $name] = [
                    'name' => $match[1],
                    'time' => (int) substr($match[2], 0, -6),
                    'until' => (int) ($match[3] ?? 0),
                    'token' => $match[4] ?? '',
                ];
            }
        }

        return $files;
    }

    /** @return array<int, string> */
    private function temporaryFiles(): array
    {
        $paths = [];
        // Not glob(): the developer's folder name may hold brackets.
        foreach (is_dir($this->directory) ? (array) @scandir($this->directory) : [] as $name) {
            if (substr((string) $name, -4) === '.tmp') {
                $paths[] = $this->directory . '/' . $name;
            }
        }

        return $paths;
    }
}
