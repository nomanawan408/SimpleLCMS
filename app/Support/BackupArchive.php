<?php

namespace App\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Provenance and naming rules for backup archives.
 *
 * Restore replays SQL into the database with full privileges, so the single
 * most important property is that the archive was produced by this system.
 * Every archive gets an HMAC sidecar at creation; restore refuses anything
 * that does not verify.
 */
class BackupArchive
{
    /** Backups are named by the command, never by user input. */
    public const FILENAME_PATTERN = '/^backup-\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}-[0-9a-f]{8}\.tar\.gz$/';

    /** Hard ceiling for an uploaded archive (20 GiB). */
    public const MAX_UPLOAD_BYTES = 20 * 1024 * 1024 * 1024;

    public static function directory(): string
    {
        return storage_path('app/backups');
    }

    /**
     * Resolve a caller-supplied name to a path inside the backup directory.
     *
     * basename() strips any directory component, and the pattern then admits
     * only names this system generates -- so no traversal, and no pointing at
     * an unrelated file that happens to sit in the directory.
     */
    public static function pathFor(string $filename): string
    {
        $safe = basename($filename);

        if (! preg_match(self::FILENAME_PATTERN, $safe)) {
            throw new RuntimeException('Not a recognised backup filename.');
        }

        return self::directory().'/'.$safe;
    }

    public static function signaturePathFor(string $archivePath): string
    {
        return $archivePath.'.sig';
    }

    public static function metaPathFor(string $archivePath): string
    {
        return $archivePath.'.meta.json';
    }

    /**
     * Cache what the archive contains next to it, so listing a directory of
     * multi-gigabyte backups never has to decompress them just to read a
     * manifest that sits at the end of the tar.
     */
    public static function writeMeta(string $archivePath, bool $database, bool $files, ?string $createdAt = null): void
    {
        file_put_contents(self::metaPathFor($archivePath), json_encode([
            'contents' => ['database' => $database, 'files' => $files],
            'created_at' => $createdAt,
        ], JSON_PRETTY_PRINT));

        @chmod(self::metaPathFor($archivePath), 0600);
    }

    /**
     * Write the provenance signature for a freshly created archive.
     */
    public static function sign(string $archivePath): void
    {
        file_put_contents(self::signaturePathFor($archivePath), self::computeSignature($archivePath));
        @chmod(self::signaturePathFor($archivePath), 0600);
    }

    /**
     * Verify that an archive was produced by this installation and is intact.
     */
    public static function verify(string $archivePath): bool
    {
        $sigPath = self::signaturePathFor($archivePath);

        if (! is_file($archivePath) || ! is_file($sigPath)) {
            return false;
        }

        return hash_equals(
            trim((string) file_get_contents($sigPath)),
            self::computeSignature($archivePath)
        );
    }

    /**
     * Streaming HMAC keyed on APP_KEY, so the signature cannot be forged
     * without the application key and large archives are never held in memory.
     */
    private static function computeSignature(string $archivePath): string
    {
        return hash_hmac_file('sha256', $archivePath, self::key());
    }

    private static function key(): string
    {
        $key = config('app.key');

        if (blank($key)) {
            throw new RuntimeException('APP_KEY must be set to sign or verify backups.');
        }

        return str_starts_with($key, 'base64:')
            ? base64_decode(substr($key, 7))
            : $key;
    }

    /**
     * Validate an uploaded archive before any of it is restored.
     *
     * An uploaded file cannot carry the sidecar signature that proves an
     * archive came from this installation, so instead we prove it is
     * structurally a SimpleLawyer backup: one generated-name directory, a
     * readable manifest, no links or traversal, and the parts the manifest
     * promises. The caller still requires an explicit typed confirmation
     * before replaying it.
     *
     * @return array{database: bool, files: bool, created_at: ?string, top_level: string}
     */
    public static function inspect(string $archivePath): array
    {
        if (! is_file($archivePath) || filesize($archivePath) === 0) {
            throw new RuntimeException('The uploaded file is empty.');
        }

        if (filesize($archivePath) > self::MAX_UPLOAD_BYTES) {
            throw new RuntimeException('The uploaded archive is too large.');
        }

        $handle = fopen($archivePath, 'rb');
        $magic = $handle ? fread($handle, 2) : '';
        if ($handle) {
            fclose($handle);
        }

        if ($magic !== "\x1f\x8b") {
            throw new RuntimeException('The uploaded file is not a gzip archive.');
        }

        // Only regular files and directories may be restored. Links, devices
        // and FIFOs would let extraction write through a path outside the
        // restore directory or produce something other than a document.
        $verbose = new Process(['tar', '-tvzf', $archivePath], null, null, null, 0);
        $verbose->mustRun();

        foreach (preg_split('/\R/', trim($verbose->getOutput())) ?: [] as $line) {
            if ($line !== '' && ! in_array($line[0], ['-', 'd'], true)) {
                throw new RuntimeException('The archive contains an entry that is not a file or folder.');
            }
        }

        $listing = new Process(['tar', '-tzf', $archivePath], null, null, null, 0);
        $listing->mustRun();

        $members = array_values(array_filter(array_map(
            fn (string $member) => rtrim($member, '/'),
            preg_split('/\R/', trim($listing->getOutput())) ?: []
        ), fn (string $member) => $member !== ''));

        if ($members === []) {
            throw new RuntimeException('The archive is empty.');
        }

        foreach ($members as $member) {
            if (str_starts_with($member, '/')
                || str_contains($member, '\\')
                || preg_match('#(^|/)\.\.(/|$)#', $member)) {
                throw new RuntimeException('The archive contains an unsafe path.');
            }
        }

        $topLevels = array_unique(array_map(
            fn (string $member) => explode('/', $member, 2)[0],
            $members
        ));

        if (count($topLevels) !== 1) {
            throw new RuntimeException('The archive must contain a single backup folder.');
        }

        $topLevel = (string) reset($topLevels);

        if (! preg_match('/^backup-\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}-[0-9a-f]{8}$/', $topLevel)) {
            throw new RuntimeException('The archive does not look like a SimpleLawyer backup.');
        }

        $manifestProcess = new Process([
            'tar', '-xzOf', $archivePath, '--occurrence=1', "{$topLevel}/manifest.json",
        ], null, null, null, 0);
        $manifestProcess->run();

        $manifest = $manifestProcess->isSuccessful()
            ? json_decode(trim($manifestProcess->getOutput()), true)
            : null;

        if (! is_array($manifest) || ! isset($manifest['contents']) || ! is_array($manifest['contents'])) {
            throw new RuntimeException('The archive has no readable manifest.');
        }

        $database = (bool) ($manifest['contents']['database'] ?? false);
        $files = (bool) ($manifest['contents']['files'] ?? false);

        if (! $database && ! $files) {
            throw new RuntimeException('The archive contains nothing to restore.');
        }

        $memberSet = array_flip($members);

        if ($database && ! isset($memberSet["{$topLevel}/database.sql"])) {
            throw new RuntimeException('The archive is missing its database dump.');
        }

        if ($files) {
            $hasStorage = false;
            foreach ($members as $member) {
                if (str_starts_with($member, "{$topLevel}/storage/")) {
                    $hasStorage = true;
                    break;
                }
            }

            if (! $hasStorage) {
                throw new RuntimeException('The archive is missing its document store.');
            }
        }

        return [
            'database' => $database,
            'files' => $files,
            'created_at' => is_string($manifest['created_at'] ?? null) ? $manifest['created_at'] : null,
            'top_level' => $topLevel,
        ];
    }

    /**
     * Reads the manifest out of an archive without unpacking the whole thing,
     * so the console can show what each backup actually contains.
     *
     * Archives written before manifests existed report both parts present,
     * which is what they always held.
     */
    public static function contents(string $archivePath): array
    {
        $default = ['database' => true, 'files' => true, 'created_at' => null];

        $metaPath = self::metaPathFor($archivePath);

        if (is_file($metaPath)) {
            $meta = json_decode((string) file_get_contents($metaPath), true);

            if (is_array($meta) && isset($meta['contents'])) {
                return [
                    'database' => (bool) ($meta['contents']['database'] ?? true),
                    'files' => (bool) ($meta['contents']['files'] ?? true),
                    'created_at' => $meta['created_at'] ?? null,
                ];
            }
        }

        $process = new Process(
            ['tar', '-xzOf', $archivePath, '--wildcards', '--occurrence=1', '*/manifest.json'],
            null,
            null,
            null,
            0
        );
        $process->run();

        if (! $process->isSuccessful()) {
            return $default;
        }

        $manifest = json_decode(trim($process->getOutput()), true);

        if (! is_array($manifest) || ! isset($manifest['contents'])) {
            return $default;
        }

        return [
            'database' => (bool) ($manifest['contents']['database'] ?? true),
            'files' => (bool) ($manifest['contents']['files'] ?? true),
            'created_at' => $manifest['created_at'] ?? null,
        ];
    }
}
