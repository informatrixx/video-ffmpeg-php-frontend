<?php

declare(strict_types=1);

namespace App;

final class PathService
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function assertInputFile(string $path): string
    {
        $realPath = realpath($path);
        if ($realPath === false || !is_file($realPath)) {
            throw new \RuntimeException("Input file not found: {$path}");
        }

        if (!is_readable($realPath)) {
            throw new \RuntimeException("Input file is not readable: {$path}");
        }

        if (!$this->isWithinRoots($realPath, $this->config->inputRoots())) {
            throw new \RuntimeException("Input file outside allowed roots: {$path}");
        }

        return $realPath;
    }

    public function assertInputFolder(string $path): string
    {
        $realPath = realpath($path);
        if ($realPath === false || !is_dir($realPath)) {
            throw new \RuntimeException("Input folder not found: {$path}");
        }

        if (!is_readable($realPath)) {
            throw new \RuntimeException("Input folder is not readable: {$path}");
        }

        if (!$this->isWithinRoots($realPath, $this->config->inputRoots())) {
            throw new \RuntimeException("Input folder outside allowed roots: {$path}");
        }

        return rtrim($realPath, '/');
    }

    public function assertOutputFolder(string $path): string
    {
        $realPath = realpath($path);
        if ($realPath === false || !is_dir($realPath)) {
            throw new \RuntimeException("Output folder not found: {$path}");
        }

        return $this->assertOutputFolderPath($realPath);
    }

    public function assertWritableOutputFolder(string $path): string
    {
        $realPath = $this->assertOutputFolder($path);
        if (!is_writable($realPath)) {
            throw new \RuntimeException("Output folder is not writable: {$path}");
        }

        return $realPath;
    }

    public function assertOutputFolderPath(string $path): string
    {
        $normalizedPath = $this->normalizeAbsolutePath($path);
        if (!$this->isWithinRoots($normalizedPath, $this->config->outputRoots())) {
            throw new \RuntimeException("Output folder outside allowed roots: {$path}");
        }

        return $normalizedPath;
    }

    public function ensureWritableOutputFolder(string $path): string
    {
        $normalizedPath = $this->assertOutputFolderPath($path);
        if (is_dir($normalizedPath)) {
            if (!is_writable($normalizedPath)) {
                throw new \RuntimeException("Output folder is not writable: {$path}");
            }

            return $normalizedPath;
        }

        if (!mkdir($normalizedPath, 0775, true) && !is_dir($normalizedPath)) {
            throw new \RuntimeException("Could not create output folder: {$path}");
        }

        return $this->assertWritableOutputFolder($normalizedPath);
    }

    public function outputFolderWriteIssue(string $path): ?string
    {
        try {
            $normalizedPath = $this->assertOutputFolderPath($path);
        } catch (\Throwable $throwable) {
            return $throwable->getMessage();
        }

        if (is_dir($normalizedPath)) {
            return is_writable($normalizedPath)
                ? null
                : "Output folder is not writable: {$normalizedPath}";
        }

        if (file_exists($normalizedPath) && !is_dir($normalizedPath)) {
            return "A file already exists at the output folder path: {$normalizedPath}";
        }

        $parent = dirname($normalizedPath);
        while ($parent !== '/' && !file_exists($parent)) {
            $parent = dirname($parent);
        }

        if (!is_dir($parent)) {
            return "No writable parent folder found for output path: {$normalizedPath}";
        }

        if (!$this->isWithinRoots($parent, $this->config->outputRoots())) {
            return "Output folder outside allowed roots: {$normalizedPath}";
        }

        return is_writable($parent)
            ? null
            : "Parent output folder is not writable: {$parent}";
    }

    public function createOutputFolder(string $parentPath, string $folderName): string
    {
        $parentPath = $this->assertWritableOutputFolder($parentPath);
        $folderName = trim($folderName);

        if ($folderName === '' || $folderName === '.' || $folderName === '..') {
            throw new \RuntimeException('Folder name must not be empty');
        }

        if (preg_match('/[\/\\\\]/', $folderName) === 1) {
            throw new \RuntimeException('Folder name must not contain path separators');
        }

        if (preg_match('/[\x00-\x1f]/', $folderName) === 1) {
            throw new \RuntimeException('Folder name contains invalid control characters');
        }

        $targetPath = $parentPath . '/' . $folderName;
        if (file_exists($targetPath)) {
            if (!is_dir($targetPath)) {
                throw new \RuntimeException("A file with the same name already exists: {$folderName}");
            }

            return $this->assertWritableOutputFolder($targetPath);
        }

        if (!mkdir($targetPath, 0775)) {
            throw new \RuntimeException("Could not create folder: {$folderName}");
        }

        return $this->assertWritableOutputFolder($targetPath);
    }

    public function normalizeOutputFileName(?string $fileName, ?string $fallbackBaseName = null, string $defaultExtension = 'mkv'): string
    {
        $fallbackBaseName = trim((string) ($fallbackBaseName ?? 'output'));
        $fileName = trim((string) ($fileName ?? ''));
        $fileName = str_replace(['\\', '/'], '-', basename($fileName));
        $fileName = preg_replace('/[\x00-\x1f<>:"|?*]+/', '-', $fileName) ?? '';
        $fileName = trim((string) preg_replace('/\s+/', ' ', $fileName), " .\t\n\r\0\x0B");

        if ($fileName === '') {
            $base = $fallbackBaseName !== '' ? $fallbackBaseName : 'output';
            $fileName = $base . '.' . ltrim($defaultExtension, '.');
        }

        if (pathinfo($fileName, PATHINFO_EXTENSION) === '') {
            $fileName .= '.' . ltrim($defaultExtension, '.');
        }

        return $fileName;
    }

    public function resolveOutputPath(string $folder, string $fileName, ?string $strategy = null): array
    {
        $folder = $this->assertOutputFolder($folder);
        $fileName = $this->normalizeOutputFileName($fileName);
        $candidate = $folder . '/' . $fileName;
        $strategy = strtolower((string) $strategy);
        if (!in_array($strategy, ['move', 'overwrite', 'error'], true)) {
            $strategy = $this->config->outputFileExistsStrategy();
        }

        if ($strategy === 'overwrite') {
            return [
                'folder' => $folder,
                'file_name' => $fileName,
                'path' => $candidate,
            ];
        }

        foreach ($this->outputNames($fileName, $strategy) as $nextFileName) {
            $nextPath = $folder . '/' . $nextFileName;
            clearstatcache(true, $nextPath);
            if (!file_exists($nextPath) && !is_link($nextPath)) {
                return [
                    'folder' => $folder,
                    'file_name' => $nextFileName,
                    'path' => $nextPath,
                ];
            }
        }

        if ($strategy === 'error') {
            throw new \RuntimeException("Output file already exists: {$candidate}");
        }
        throw new \RuntimeException("Unable to resolve unique output file name for {$candidate}");
    }

    public function assertOutputIsNotInput(string $outputPath, array $inputPaths): void
    {
        clearstatcache(true);
        $canonicalOutput = realpath($outputPath);
        $outputStat = $canonicalOutput !== false ? @stat($canonicalOutput) : false;

        foreach ($inputPaths as $inputPath) {
            $canonicalInput = realpath($inputPath);
            $inputStat = $canonicalInput !== false ? @stat($canonicalInput) : false;
            if ($outputPath === $inputPath
                || ($canonicalOutput !== false && $canonicalOutput === $canonicalInput)
                || ($outputStat !== false && $inputStat !== false
                    && $outputStat['dev'] === $inputStat['dev'] && $outputStat['ino'] === $inputStat['ino'])
            ) {
                throw new \RuntimeException("Output file matches an input file: {$outputPath}");
            }
        }
    }

    public function assertHardlinkPublicationSupported(string $folder): void
    {
        $folder = $this->assertWritableOutputFolder($folder);
        $probe = $folder . '/.quma.link-probe.' . bin2hex(random_bytes(12));
        $file = @fopen($probe, 'xb');
        if ($file === false) {
            throw new \RuntimeException("Could not create an output probe in: {$folder}");
        }
        fclose($file);

        try {
            if (!function_exists('link') || !@link($probe, $probe . '.link')) {
                throw new \RuntimeException("Output folder must support hard links for move/error: {$folder}");
            }
            @unlink($probe . '.link');
        } finally {
            @unlink($probe);
        }
    }

    public function discardTemporaryVideoOutput(array $job): bool
    {
        $path = $job['temporary_output_path'] ?? null;
        if ($path === null) {
            return true;
        }
        $prefix = '.quma.' . (preg_replace('/[^A-Za-z0-9._-]/', '-', $job['id']) ?? '') . '.';
        $name = basename($path);
        $folder = dirname($path);
        clearstatcache(true);
        if ($folder !== rtrim($job['output_folder'], '/')
            || !str_starts_with($name, $prefix)
            || preg_match('/^[a-f0-9]{12}\..+$/D', substr($name, strlen($prefix))) !== 1
            || !$this->isWithinRoots($folder, $this->config->outputRoots())
        ) {
            return false;
        }
        if (!is_dir($folder)) {
            return false;
        }
        if (realpath($folder) !== $folder || is_link($path)) {
            return false;
        }
        $lockPath = $path . '.lock';
        $stagingPath = $path . '.publish';
        if (!file_exists($lockPath) && !is_link($lockPath)) {
            return !file_exists($path) && !file_exists($stagingPath) && !is_link($stagingPath);
        }
        if (is_link($lockPath) || !is_file($lockPath)) {
            return false;
        }
        $lock = @fopen($lockPath, 'r+b');
        if ($lock === false) {
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return false;
            }
            clearstatcache(true);
            $openLock = fstat($lock);
            $currentLock = @lstat($lockPath);
            if ($openLock === false || $currentLock === false
                || $openLock['dev'] !== $currentLock['dev'] || $openLock['ino'] !== $currentLock['ino']
            ) {
                return false;
            }
            $stagingIdentity = $this->outputFileIdentity($stagingPath);
            if (is_link($stagingPath) || (file_exists($stagingPath)
                && ($stagingIdentity === null || $stagingIdentity !== $this->outputFileIdentity($path)
                    || !@unlink($stagingPath)))
            ) {
                return false;
            }
            if (is_link($path) || (file_exists($path) && (!is_file($path) || !@unlink($path)))) {
                return false;
            }
            return @unlink($lockPath);
        } finally {
            fclose($lock);
        }
    }

    public function finalizeVideoOutput(
        string $temporaryPath,
        string $finalPath,
        string $strategy,
        array $inputPaths,
        ?callable $recordPublication = null
    ): string
    {
        clearstatcache(true);
        $identity = $this->outputFileIdentity($temporaryPath);
        if (dirname($temporaryPath) !== dirname($finalPath) || $temporaryPath === $finalPath
            || $identity === null
        ) {
            throw new \RuntimeException("Invalid temporary output file: {$temporaryPath}");
        }

        if ($strategy === 'overwrite') {
            $this->assertOutputIsNotInput($finalPath, $inputPaths);
            $renameSource = $temporaryPath;
            // Rename a second name when possible so the original inode remains pinned.
            if ($recordPublication !== null && function_exists('link') && @link($temporaryPath, $temporaryPath . '.publish')) {
                $renameSource .= '.publish';
            }
            if ($recordPublication !== null) {
                $recordPublication($finalPath, $identity);
            }
            if (!@rename($renameSource, $finalPath)) {
                throw new \RuntimeException("Failed to replace output file: {$finalPath}");
            }
            return $finalPath;
        }

        foreach ($this->outputNames(basename($finalPath), $strategy) as $fileName) {
            $candidate = dirname($finalPath) . '/' . $fileName;
            $this->assertOutputIsNotInput($candidate, $inputPaths);
            if ($recordPublication !== null) {
                $recordPublication($candidate, $identity);
            }
            // link() publishes the completed file only if the destination is free.
            if (@link($temporaryPath, $candidate)) {
                // The worker retains this link until the completed status is committed.
                if ($recordPublication === null) {
                    @unlink($temporaryPath);
                }
                return $candidate;
            }
            clearstatcache(true, $candidate);
            if (!file_exists($candidate) && !is_link($candidate)) {
                throw new \RuntimeException("Failed to publish output file: {$candidate}");
            }
        }

        if ($strategy === 'error') {
            throw new \RuntimeException("Final output file already exists: {$finalPath}");
        }
        throw new \RuntimeException("Unable to resolve unique output file name for {$finalPath}");
    }

    public function outputFileIdentity(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            return null;
        }

        return [
            'dev' => $stat['dev'],
            'ino' => $stat['ino'],
        ];
    }

    public function recoveredPublication(array $job): ?array
    {
        $result = $job['result'] ?? [];
        $publication = $result['pending_publication'] ?? null;
        $temporaryPath = $job['temporary_output_path'] ?? null;
        if ($publication === null || $temporaryPath === null || $temporaryPath !== $publication['temporary_path']) {
            return null;
        }

        $target = $publication['target'];
        if (dirname($target) !== dirname($temporaryPath) || $target === $temporaryPath) {
            return null;
        }

        // Older entries also recorded size and mtime, which can change in place.
        $identity = [
            'dev' => $publication['identity']['dev'],
            'ino' => $publication['identity']['ino'],
        ];
        $targetIdentity = $this->outputFileIdentity($target);
        $temporaryIdentity = $this->outputFileIdentity($temporaryPath);
        if ($targetIdentity !== $identity || $temporaryIdentity !== $identity) {
            unset($result['pending_publication']);
            $result['publication_conflict'] = $target;
            return $result;
        }

        unset($result['pending_publication']);
        $result['output_path'] = $result['final_output_path'] = $target;
        return $result;
    }

    private function outputNames(string $fileName, string $strategy): \Generator
    {
        yield $fileName;
        if ($strategy === 'move') {
            $baseName = pathinfo($fileName, PATHINFO_FILENAME);
            $extension = pathinfo($fileName, PATHINFO_EXTENSION);
            for ($counter = 1; $counter <= 1000; $counter++) {
                yield $baseName . sprintf('-%03d', $counter) . ($extension !== '' ? '.' . $extension : '');
            }
        }
    }

    public function isWithinRoots(string $path, array $roots): bool
    {
        $normalizedPath = rtrim($path, '/');
        foreach ($roots as $rootPath) {
            $normalizedRoot = rtrim($rootPath, '/');
            if ($normalizedRoot === '') {
                continue;
            }
            if ($normalizedPath === $normalizedRoot || str_starts_with($normalizedPath . '/', $normalizedRoot . '/')) {
                return true;
            }
        }

        return false;
    }

    public function guessType(string $path): ?string
    {
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        $scanModules = $this->config->static()['scanModules'] ?? [];

        foreach ($scanModules as $scanModule => $scanModuleData) {
            $match = $scanModuleData['fileExtensions']['match'] ?? [];
            if (is_string($match)) {
                $match = [$match];
            }

            foreach ($match as $candidate) {
                if (is_string($candidate) && $candidate !== '' && $candidate[0] !== '/' && $candidate === $extension) {
                    return $scanModule;
                }
            }
        }

        return null;
    }

    public function listBatchCandidates(string $folder, bool $recursive = false): array
    {
        $folder = $this->assertInputFolder($folder);
        $files = [];

        if ($recursive) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)
            );
        } else {
            $iterator = new \FilesystemIterator($folder, \FilesystemIterator::SKIP_DOTS);
        }

        foreach ($iterator as $item) {
            if (!$item->isFile() || str_starts_with($item->getFilename(), '.quma.')) {
                continue;
            }

            $path = $item->getPathname();
            $type = $this->guessType($path);
            if ($type === null) {
                continue;
            }

            $files[] = [
                'path' => $path,
                'type' => $type,
            ];
        }

        usort(
            $files,
            static fn (array $left, array $right): int => strcmp($left['path'], $right['path'])
        );

        return $files;
    }

    private function normalizeAbsolutePath(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path));
        if ($path === '' || $path[0] !== '/') {
            throw new \RuntimeException("Path must be absolute: {$path}");
        }

        $segments = explode('/', $path);
        $normalizedSegments = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw new \RuntimeException("Path must not contain parent traversal: {$path}");
            }

            if (preg_match('/[\x00-\x1f]/', $segment) === 1) {
                throw new \RuntimeException("Path contains invalid control characters: {$path}");
            }

            $normalizedSegments[] = $segment;
        }

        return '/' . implode('/', $normalizedSegments);
    }
}
