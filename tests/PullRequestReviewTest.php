<?php

declare(strict_types=1);

require_once __DIR__ . '/../shared/app/bootstrap.php';

use App\ArchiveAnalyzer;
use App\BatchService;
use App\Config;
use App\Database;
use App\FfmpegCommandBuilder;
use App\MediaAnalyzer;
use App\PathService;
use App\QueueWorker;
use App\Repository;
use App\TemplateEngine;
use App\WorkspaceService;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectFailure(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), $message), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected failure: {$message}");
}

function testOutputFinalization(PathService $paths, Config $config, string $root): void
{
    $source = "{$root}/source.mkv";
    $output = "{$root}/output.mkv";
    $temporary = "{$root}/.quma.test.mkv";
    file_put_contents($source, 'source');
    file_put_contents($temporary, 'encoded');
    $builder = new FfmpegCommandBuilder($config, $paths);
    $job = [
        'source_path' => $source,
        'output_folder' => $root,
        'output_file' => basename($source),
        'compiled_plan' => ['options' => ['overwrite' => true]],
    ];
    expectFailure(fn () => $builder->build($job), 'matches an input');

    $job['output_file'] = basename($output);
    $job['compiled_plan']['inputs'] = [
        ['input_id' => 'primary', 'source_path' => $source],
        ['input_id' => 'joined', 'source_path' => "{$root}/joined.srt"],
    ];
    file_put_contents("{$root}/joined.srt", 'subtitle');
    symlink("{$root}/joined.srt", $output);
    expectFailure(fn () => $builder->build($job), 'matches an input');
    unlink($output);

    $paths->resolveOutputPath($root, basename($output), 'overwrite');
    link($source, $output);
    expectFailure(fn () => $paths->finalizeVideoOutput($temporary, $output, 'overwrite', [$source]), 'matches an input');
    check(file_get_contents($source) === 'source' && file_get_contents($temporary) === 'encoded', 'Source or temporary output was modified');
    unlink($output);

    mkdir($output);
    file_put_contents("{$output}/keep", 'existing');
    expectFailure(fn () => $paths->finalizeVideoOutput($temporary, $output, 'overwrite', [$source]), 'Failed to replace');
    check(file_get_contents("{$output}/keep") === 'existing' && file_get_contents($temporary) === 'encoded', 'Failed rename lost data');
    unlink("{$output}/keep");
    rmdir($output);

    $paths->resolveOutputPath($root, basename($output), 'error');
    file_put_contents($output, 'late arrival');
    expectFailure(fn () => $paths->finalizeVideoOutput($temporary, $output, 'error', [$source]), 'already exists');
    check(file_get_contents($output) === 'late arrival', 'Error strategy clobbered an existing file');
    $paths->finalizeVideoOutput($temporary, $output, 'overwrite', [$source]);
    check(file_get_contents($output) === 'encoded' && !file_exists($temporary), 'Overwrite did not publish the temporary file');

    $target = "{$root}/parallel.mkv";
    $pids = [];
    foreach (['first', 'second'] as $name) {
        $pending = "{$root}/.quma.{$name}.mkv";
        file_put_contents($pending, $name);
        $pids[] = $pid = pcntl_fork();
        check($pid !== -1, 'Unable to fork finalization process');
        if ($pid === 0) {
            try {
                $paths->finalizeVideoOutput($pending, $target, 'move', [$source]);
                exit(0);
            } catch (Throwable $error) {
                fwrite(STDERR, $error->getMessage() . PHP_EOL);
                exit(1);
            }
        }
    }
    foreach ($pids as $pid) {
        check(pcntl_waitpid($pid, $status) === $pid && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, 'Parallel finalization failed');
    }
    $contents = [file_get_contents($target), file_get_contents("{$root}/parallel-001.mkv")];
    sort($contents);
    check($contents === ['first', 'second'], 'Parallel finalization lost an output');
}

function testTemplatesAndBatches(Config $config, PathService $paths, string $root): void
{
    $engine = new TemplateEngine($config);
    $repository = new Repository((new Database($config))->connection(), $engine, $paths);
    $schema = $engine->buildDefaultSchema();
    $schema['profiles'][0]['id'] = $schema['default_profile_id'] = 'published-a';
    $template = $repository->createTemplate(['name' => 'Review test', 'schema' => $schema, 'publish' => true]);
    $templateId = (int) $template['id'];
    $schema['profiles'][0]['id'] = $schema['default_profile_id'] = 'draft-b';
    $repository->updateTemplate($templateId, ['schema' => $schema]);
    $selectable = array_column($repository->listSelectableTemplates(), null, 'id')[$templateId];
    check($selectable['default_profile_id'] === 'published-a', 'Draft changed the published default');
    check(array_column($selectable['profiles'], 'id') === ['published-a'], 'Draft profiles leaked into job selection');
    $selection = $repository->getPublishedTemplate($templateId);
    check($selection['version']['schema']['default_profile_id'] === 'published-a', 'Wrong template selected for jobs');

    mkdir("{$root}/inputs/A", 0775, true);
    mkdir("{$root}/inputs/B");
    mkdir("{$root}/target");
    $first = "{$root}/inputs/A/clip.mkv";
    $second = "{$root}/inputs/B/clip.mkv";
    exec(
        escapeshellarg($config->ffmpegPath()) . ' -v error -f lavfi -i color=s=32x32:r=10 -t 0.2 -c:v mpeg4 '
        . escapeshellarg($first),
        $unused,
        $exitCode
    );
    check($exitCode === 0 && copy($first, $second), 'Unable to create batch fixture');

    $builder = new FfmpegCommandBuilder($config, $paths);
    $command = $builder->build([
        'source_path' => $first,
        'output_folder' => "{$root}/target",
        'output_file' => 'remux.mkv',
        'compiled_plan' => ['video_outputs' => [['input_id' => 'primary', 'source_stream_index' => 0, 'codec' => 'copy']]],
    ]);
    exec(implode(' ', array_map('escapeshellarg', $command['command'])) . ' 2>&1', $ffmpegOutput, $exitCode);
    check($exitCode === 0, 'FFmpeg failed to write the temporary remux: ' . implode(PHP_EOL, $ffmpegOutput));
    $remux = $paths->finalizeVideoOutput(
        $command['temporary_output_path'],
        $command['final_output_path'],
        'error',
        $command['input_paths']
    );
    check(is_file($remux), 'Completed remux was not published');

    $analyzer = new MediaAnalyzer($config, $paths);
    $workspace = new WorkspaceService($config, $paths, $analyzer, new ArchiveAnalyzer($config, $paths), $engine, $repository);
    $batch = new BatchService($paths, $analyzer, $engine, $repository, $workspace);
    $args = ["{$root}/inputs", true, "{$root}/target", $selection, 'published-a'];
    file_put_contents("{$root}/target/clip.mkv", 'existing');
    $preview = $batch->preview(...[...$args, true]);
    check(count($preview['items']) === 2, 'Recursive scan should find two clips');
    foreach ($preview['items'] as $item) {
        $codes = array_column($item['validation_messages'], 'code');
        check(in_array('batch_output_path_duplicate', $codes, true), 'Duplicate target was not reported on both rows');
        check(in_array('output_exists_overwrite', $codes, true), 'Global overwrite was not applied to the first preview');
        check($item['compiled_plan']['options']['overwrite'] === true, 'Plan ignored global overwrite');
    }
    expectFailure(fn () => $batch->create(...['Duplicate targets', ...$args, true]), 'Batch-Eintrag enthaelt noch Fehler');
    check($repository->listBatches() === [], 'Rejected batch was persisted');

    foreach ([[true, false], [false, true]] as [$global, $override]) {
        $items = [
            ['source_path' => $first, 'overrides' => ['overwrite' => $override]],
            ['source_path' => $second, 'enabled' => false],
        ];
        $item = $batch->preview(...[...$args, $global, $items])['items'][0];
        check($item['compiled_plan']['options']['overwrite'] === $override, 'Explicit overwrite override ignored');
        check(!in_array('batch_output_path_duplicate', array_column($item['validation_messages'], 'code'), true), 'Disabled row caused a conflict');
        $batch->create(...['Valid batch', ...$args, $global, $items]);
    }
    $items = [['source_path' => $first]];
    $batch->create(...['Inherited overwrite', ...$args, true, $items]);
    $jobs = $repository->listJobs();
    $queued = array_map(static fn (array $job): bool => $job['compiled_plan']['options']['overwrite_output'], $jobs);
    sort($queued);
    check($queued === [false, true, true], 'Queued plans lost their overwrite settings');

    $completed = $repository->markJobCompleted($jobs[0]['id'], ['final_output_path' => "{$root}/target/clip-001.mkv"]);
    check($completed['output_file'] === 'clip-001.mkv', 'Queue still shows the requested filename after a late conflict');
}

function testProgress(): void
{
    $worker = (new ReflectionClass(QueueWorker::class))->newInstanceWithoutConstructor();
    $extract = new ReflectionMethod(QueueWorker::class, 'extractProcessedSeconds');
    $resolve = new ReflectionMethod(QueueWorker::class, 'resolveProcessedSeconds');
    $first = $extract->invoke($worker, ['out_time' => '00:00:01.000000']);
    $second = $extract->invoke($worker, ['out_time' => 'N/A', 'out_time_us' => '21000000']);
    check($resolve->invoke($worker, $first, 100.0, false, 40.0) === 1.0, 'First packet was not accepted');
    check($resolve->invoke($worker, $second, 101.0, false, 40.0) === 21.0, '20x progress jump was rejected');
    (new ReflectionProperty(QueueWorker::class, 'lastProgressSpeed'))->setValue($worker, 20.0);
    check($resolve->invoke($worker, null, 102.0, false, 40.0) === 40.0, 'Missing packet was not estimated');
    check($resolve->invoke($worker, 23.0, 103.0, false, 40.0) === 23.0, 'Estimate masked a later valid packet');
    check($extract->invoke($worker, ['out_time_ms' => '50000']) === 0.05, 'Legacy FFmpeg field was read in the wrong unit');
    check($resolve->invoke($worker, 50.0, 104.0, false, 40.0) === 40.0, 'Progress exceeded media duration');
}

function testTemporaryOutputRecovery(Config $config, PathService $paths, string $root): void
{
    $runtime = App\Runtime::boot();
    (new ReflectionProperty(App\Runtime::class, 'config'))->setValue($runtime, $config);
    $repository = $runtime->repository();
    $source = "{$root}/recovery-source.mkv";
    file_put_contents($source, 'source');
    $job = $repository->createJob([
        'source_path' => $source,
        'output_folder' => $root,
        'output_file' => 'recovery-target.mkv',
        'compiled_plan' => ['options' => ['overwrite' => true]],
    ]);
    $temporary = "{$root}/.quma.{$job['id']}.123456789abc.mkv";
    $foreign = "{$root}/.quma.foreign.mkv";
    file_put_contents($temporary, 'partial output');
    file_put_contents($foreign, 'foreign file');

    $lock = fopen($temporary . '.lock', 'x+b');
    check(flock($lock, LOCK_EX | LOCK_NB), 'Could not lock recovery fixture');
    $process = proc_open(['/bin/sleep', '30'], [3 => $lock], $pipes);
    check(is_resource($process), 'Could not start encoder stand-in');
    fclose($lock);
    try {
        $repository->updateJobStatus($job['id'], 'running', null, ['temporary_output_path' => $temporary]);
        $recover = fn (array $candidate): bool => $paths->discardTemporaryVideoOutput($candidate);
        $repository->recoverInterruptedJobs($recover);
        check(is_file($temporary) && $repository->getJob($job['id'])['status'] === 'running', 'Recovery touched an active output after the parent closed its lock');
    } finally {
        proc_terminate($process, SIGKILL);
        proc_close($process);
    }

    $repository->recoverInterruptedJobs($recover);
    $recovered = $repository->getJob($job['id']);
    check($recovered['status'] === 'queued' && $recovered['temporary_output_path'] === null, 'Interrupted job was not recovered');
    check(!file_exists($temporary) && !file_exists($temporary . '.lock'), 'Interrupted output was not removed');
    check(file_get_contents($foreign) === 'foreign file', 'Recovery deleted a foreign file');
    $foreignJob = array_replace($recovered, ['temporary_output_path' => $foreign]);
    check(!$paths->discardTemporaryVideoOutput($foreignJob) && is_file($foreign), 'Foreign path passed ownership validation');

    // A finalization failure retains the completed media until the next attempt.
    file_put_contents($temporary, 'encoded output');
    touch($temporary . '.lock');
    $repository->updateJob($job['id'], ['temporary_output_path' => $temporary]);
    $repository->markJobFailed($job['id'], 'Finalization failed', ['temporary_output_path' => $temporary]);
    $retried = $repository->retryJob($job['id']);
    check($retried['result'] === null && $retried['temporary_output_path'] === $temporary, 'Retry lost the previous attempt path');
    $configSettings = $config->all();
    $configSettings['Binaries']['ffmpeg'] = '/bin/false';
    $configSettings['Runtime']['WorkerFeedbackFile'] = "{$root}/worker-feedback.jsonl";
    (new ReflectionProperty(Config::class, 'config'))->setValue($config, $configSettings);
    (new QueueWorker($runtime))->run(true);
    check($repository->getJob($job['id'])['status'] === 'failed', 'Retry did not run the test encoder');
    check(!file_exists($temporary) && !file_exists($temporary . '.lock'), 'Retry left the previous attempt behind');
    check($repository->getJob($job['id'])['temporary_output_path'] === null, 'Failed retry left its temporary path registered');

    mkdir("{$root}/nested");
    file_put_contents("{$root}/nested/.quma.interrupted.mkv", 'partial');
    file_put_contents("{$root}/nested/clip.mkv", 'source');
    $pathsFound = array_column($paths->listBatchCandidates($root, true), 'path');
    check(in_array("{$root}/nested/clip.mkv", $pathsFound, true), 'Recursive scan lost a real input');
    check(array_filter($pathsFound, static fn (string $path): bool => str_starts_with(basename($path), '.quma.')) === [], 'Recursive scan included temporary output');
}

function waitForReviewTest(callable $condition, string $message, float $seconds = 10.0): void
{
    $deadline = microtime(true) + $seconds;
    do {
        if ($condition()) {
            return;
        }
        usleep(20_000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException($message);
}

function testCrashAfterPublication(Config $config, string $root): void
{
    $settings = $config->all();
    $settings['Runtime']['DatabaseDsn'] = "sqlite:{$root}/publication.sqlite";
    $settings['Runtime']['WorkerFeedbackFile'] = "{$root}/publication-feedback.jsonl";
    (new ReflectionProperty(Config::class, 'config'))->setValue($config, $settings);
    $runtimeWithConfig = static function () use ($config): App\Runtime {
        $runtime = App\Runtime::boot();
        (new ReflectionProperty(App\Runtime::class, 'config'))->setValue($runtime, $config);
        return $runtime;
    };

    foreach (['move', 'error', 'overwrite', 'move-replaced', 'error-replaced', 'overwrite-replaced', 'overwrite-reused-inode', 'foreign'] as $case) {
        $strategy = explode('-', $case, 2)[0];
        $repository = $runtimeWithConfig()->repository();
        $folder = "{$root}/publication-{$case}";
        mkdir($folder);
        $source = "{$folder}/source.mkv";
        $target = "{$folder}/encoded.mkv";
        file_put_contents($source, 'source');
        $job = $repository->createJob([
            'source_path' => $source,
            'output_folder' => $folder,
            'output_file' => basename($target),
            'compiled_plan' => ['options' => []],
        ]);
        $id = $job['id'];
        $temporary = "{$folder}/.quma.{$id}.123456789abc.mkv";
        file_put_contents($temporary, 'completed encode');
        touch($temporary . '.lock');
        if ($strategy !== 'error') {
            file_put_contents($target, 'existing file');
        }

        $pid = pcntl_fork();
        check($pid !== -1, 'Unable to fork publisher');
        if ($pid === 0) {
            try {
                $runtime = $runtimeWithConfig();
                $repo = $runtime->repository();
                $repo->acquireNextRunnableJob(getmypid());
                $activeJob = $repo->updateJob($id, ['temporary_output_path' => $temporary]);
                if ($case === 'foreign') {
                    $repo->recordOutputPublication($id, $temporary, ['pending_publication' => [
                        'temporary_path' => $temporary,
                        'target' => $target,
                        'identity' => $runtime->paths()->outputFileIdentity($temporary),
                        'strategy' => 'error',
                    ]]);
                } else {
                    $worker = new QueueWorker($runtime);
                    (new ReflectionProperty(QueueWorker::class, 'activeJob'))->setValue($worker, $activeJob);
                    (new ReflectionProperty(QueueWorker::class, 'activeCommand'))->setValue($worker, [
                        'temporary_output_path' => $temporary,
                        'final_output_path' => $target,
                        'output_file_exists_strategy' => $strategy,
                        'input_paths' => [$source],
                    ]);
                    (new ReflectionMethod(QueueWorker::class, 'finalizeCompletedVideoOutput'))->invoke($worker, [
                        'exit_code' => 0,
                        'temporary_output_path' => $temporary,
                    ]);
                    // Interrupt the real publication path before markJobCompleted().
                }
                posix_kill(getmypid(), SIGKILL);
                exit(1);
            } catch (Throwable $error) {
                fwrite(STDERR, $error->getMessage() . PHP_EOL);
                exit(1);
            }
        }
        pcntl_waitpid($pid, $status);
        check(pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL, 'Publisher did not reach crash point');
        check($repository->getJob($id)['status'] === 'running', 'Job completed before the simulated crash');

        $restarted = $runtimeWithConfig();
        if ($case === 'foreign') {
            $restarted->repository()->recoverInterruptedJobs(
                $restarted->paths()->discardTemporaryVideoOutput(...),
                null,
                $restarted->paths()->recoveredPublication(...)
            );
            check($repository->getJob($id)['status'] === 'failed', 'Unconfirmed publication should be held for inspection');
            check(file_get_contents($target) === 'existing file', 'Recovery touched a foreign file');
            check(file_get_contents($temporary) === 'completed encode', 'Recovery removed the unconfirmed encode');
            continue;
        }

        $actualTarget = $strategy === 'move' ? "{$folder}/encoded-001.mkv" : $target;
        if (str_ends_with($case, '-replaced') || $case === 'overwrite-reused-inode') {
            $replacement = "{$folder}/replacement.mkv";
            file_put_contents($replacement, 'externally replaced output');
            rename($replacement, $actualTarget);
            if ($case === 'overwrite-reused-inode') {
                // Emulate an overwrite without a retained link and stat returning the journaled inode.
                unlink($temporary);
                $journal = $repository->getJob($id)['result'];
                $journal['pending_publication']['identity'] = $restarted->paths()->outputFileIdentity($actualTarget);
                $repository->recordOutputPublication($id, $temporary, $journal);
            }
            (new QueueWorker($restarted))->run(true);
            $failed = $repository->getJob($id);
            check($failed['status'] === 'failed', "Ambiguous {$case} was not reported as a conflict");
            check(($failed['result']['publication_conflict'] ?? null) === $actualTarget, 'Conflict lost its target path');
            check(file_get_contents($actualTarget) === 'externally replaced output', 'Recovery overwrote a replacement file');
            check(count(glob("{$folder}/encoded*.mkv")) === ($strategy === 'move' ? 2 : 1), 'Conflict recovery duplicated the output');
            (new QueueWorker($runtimeWithConfig()))->run(true);
            $held = $repository->getJob($id);
            check($held['status'] === 'failed', 'A later recovery requeued the conflict');
            if ($case !== 'overwrite-reused-inode') {
                check($held['temporary_output_path'] === $temporary && file_get_contents($temporary) === 'completed encode', 'Recovery discarded the finished encode');
            }
            continue;
        }

        if ($case === 'error') {
            $legacyResult = $repository->getJob($id)['result'];
            $legacyResult['pending_publication']['identity'] += [
                'size' => filesize($actualTarget),
                'mtime' => filemtime($actualTarget),
            ];
            $repository->recordOutputPublication($id, $temporary, $legacyResult);
        }
        // A media service may update the same inode while the worker is down.
        file_put_contents($actualTarget, ' + external metadata', FILE_APPEND);
        touch($actualTarget, time() - 300);
        (new QueueWorker($restarted))->run(true);
        $completed = $repository->getJob($id);
        check($completed['status'] === 'completed', "Published {$case} job was not recovered");
        check($completed['output_file'] === basename($actualTarget) && $completed['result']['output_path'] === $actualTarget, 'Recovered the wrong name');
        check(file_get_contents($actualTarget) === 'completed encode + external metadata', 'Recovery lost the in-place change');
        check($completed['temporary_output_path'] === null && glob("{$folder}/.quma.*") === [], 'Recovery left temporary files behind');
        check(count(glob("{$folder}/encoded*.mkv")) === ($case === 'move' ? 2 : 1), 'Recovery duplicated the published output');
        if ($case === 'move') {
            check(file_get_contents($target) === 'existing file', 'Move replaced the preexisting output');
        }
    }
}

function testDeleteConflictedOutputs(Config $config, PathService $paths, string $root): void
{
    $pdo = (new Database($config))->connection();
    $repository = new Repository($pdo, new TemplateEngine($config), $paths);
    $payload = [
        'source_path' => "{$root}/deletion-source.mkv",
        'output_folder' => $root,
        'output_file' => 'deletion-target.mkv',
        'status' => 'running',
    ];
    $target = "{$root}/deletion-target.mkv";
    file_put_contents($target, 'foreign output');

    foreach ([false, true] as $isBatch) {
        $batch = $isBatch ? $repository->createBatch('Deletion test', $root, false, $root, null, null, [$payload, $payload]) : null;
        $job = $isBatch ? $batch['jobs'][1] : $repository->createJob($payload);
        $firstPath = null;
        if ($isBatch) {
            $firstId = $batch['jobs'][0]['id'];
            $firstPath = "{$root}/.quma.{$firstId}.123456789abc.mkv";
            file_put_contents($firstPath, 'first completed encode');
            touch($firstPath . '.lock');
            $repository->updateJob($firstId, ['temporary_output_path' => $firstPath]);
            $repository->markJobFailed($firstId, 'Publication conflict', ['publication_conflict' => $target]);
        }
        $id = $job['id'];
        $temporary = "{$root}/.quma.{$id}.123456789abc.mkv";
        $lockPath = $temporary . '.lock';
        file_put_contents($temporary, 'completed encode');
        check(link($temporary, $temporary . '.publish'), 'Could not create staging link');
        $lock = fopen($lockPath, 'x+b');
        check(flock($lock, LOCK_EX), 'Could not lock deletion fixture');
        $repository->updateJob($id, ['temporary_output_path' => $temporary]);
        $repository->recoverInterruptedJobs(
            $paths->discardTemporaryVideoOutput(...),
            null,
            static fn (array $candidate): ?array => $candidate['id'] === $id ? ['publication_conflict' => $target] : null
        );
        check($repository->getJob($id)['status'] === 'failed', 'Fixture did not enter publication conflict');

        $delete = $isBatch
            ? fn () => $repository->deleteBatch($batch['id'])
            : fn () => $repository->deleteJob($id);
        try {
            expectFailure($delete, 'Cannot safely remove temporary output');
            check($repository->getJob($id)['status'] === 'deleting', 'Blocked deletion lost its recorded intent');
            expectFailure(fn () => $repository->performJobAction($id, 'resume'), 'Job deletion is pending');
            check($repository->acquireNextRunnableJob() === null, 'Worker could claim a deletion-pending job');
            check($repository->getJob($id)['temporary_output_path'] === $temporary, 'Deletion lost the locked attempt');
            check(file_get_contents($temporary) === 'completed encode', 'Deletion touched the locked encode');
            check(is_file($temporary . '.publish'), 'Deletion touched the locked staging link');
            if ($isBatch) {
                $held = $repository->getBatch($batch['id']);
                check($held['status'] === 'deleting', 'Batch deletion was not visible');
                check($repository->getBatchSummary($batch['id'])['status'] === 'deleting', 'Batch snapshot hid the pending deletion');
                check($held['jobs'][0]['status'] === 'deleting' && !file_exists($firstPath), 'First encode was removed without recording deletion');
            }
        } finally {
            fclose($lock);
        }

        $pdo->exec("CREATE TEMP TRIGGER fail_job_delete BEFORE DELETE ON jobs BEGIN SELECT RAISE(ABORT, 'injected database error'); END");
        try {
            expectFailure($delete, 'injected database error');
            check($repository->getJob($id)['status'] === 'deleting', 'Database failure rolled back the deletion intent');
            check(glob("{$temporary}*") === [], 'Database fault did not occur after file cleanup');
        } finally {
            $pdo->exec('DROP TRIGGER fail_job_delete');
        }
        $delete();
        check($repository->getJob($id) === null, 'Job remained after cleanup');
        check(glob("{$temporary}*") === [], 'Deletion left temporary output or sidecars');
        check(file_get_contents($target) === 'foreign output', 'Deletion touched the published target');
        if ($isBatch) {
            check($repository->getBatch($batch['id']) === null, 'Batch remained after cleanup');
            check(glob("{$firstPath}*") === [], 'First attempt left temporary files behind');
        }
    }
}

function testBatchDeletionIsolation(Config $config, string $root): void
{
    $settings = $config->all();
    $settings['Runtime']['DatabaseDsn'] = "sqlite:{$root}/batch-deletion.sqlite";
    (new ReflectionProperty(Config::class, 'config'))->setValue($config, $settings);
    $paths = new PathService($config);
    $engine = new TemplateEngine($config);
    $pdo = (new Database($config))->connection();
    $observer = (new Database($config))->connection();
    $repository = new Repository($pdo, $engine, $paths);
    $other = new Repository($observer, $engine, $paths);
    $payload = ['source_path' => "{$root}/source.mkv", 'output_folder' => $root, 'output_file' => 'target.mkv'];
    $batch = $repository->createBatch('Isolation', $root, false, $root, null, null, [$payload, $payload]);
    [$first, $second] = array_column($batch['jobs'], 'id');
    $temporary = "{$root}/.quma.{$first}.123456789abc.mkv";
    file_put_contents($temporary, 'completed encode');
    $lock = fopen($temporary . '.lock', 'x+b');
    check(flock($lock, LOCK_EX), 'Could not lock isolation fixture');
    try {
        $repository->updateJob($first, ['temporary_output_path' => $temporary]);
        expectFailure(fn () => $repository->deleteJob($first), 'deletion pending');
        check($other->getBatchSummary($batch['id'])['status'] === 'queued', 'Individual deletion looked like batch deletion');
        check($other->acquireNextRunnableJob()['id'] === $second, 'Second job was not runnable');
        check($other->getBatch($batch['id'])['status'] === 'running', 'Individual deletion hid a running job');
        expectFailure(fn () => $repository->deleteBatch($batch['id']), 'Active jobs');
        $other->performJobAction($second, 'cancel');
        check($other->getJob($second)['status'] === 'cancel_requested', 'Active sibling lost its cancel action');
    } finally {
        fclose($lock);
    }
    $repository->deleteJob($first);
    check($other->getJob($second)['status'] === 'cancel_requested', 'Resuming individual deletion removed the sibling');
    $repository->markJobCancelled($second);

    $paused = "{$root}/.quma.{$second}.123456789abc.mkv";
    file_put_contents($paused, 'second encode');
    $lock = fopen($paused . '.lock', 'x+b');
    check(flock($lock, LOCK_EX), 'Could not lock batch fixture');
    try {
        $repository->updateJob($second, ['temporary_output_path' => $paused]);
        expectFailure(fn () => $repository->deleteBatch($batch['id']), 'deletion pending');
        check($other->getBatchSummary($batch['id'])['status'] === 'deleting', 'Explicit batch deletion was not persisted');
        expectFailure(fn () => $other->createJob($payload + ['batch_id' => $batch['id']]), 'batch pending deletion');
        check($other->acquireNextRunnableJob() === null, 'Worker claimed a job from a deleting batch');
    } finally {
        fclose($lock);
    }
    $repository->deleteBatch($batch['id']);
    check($other->getBatch($batch['id']) === null && !file_exists($paused), 'Batch deletion could not resume');

    $pdo->sqliteCreateFunction('assert_batch_hidden', static function () use ($other): int {
        check($other->listBatches() === [], 'Batch became visible before all jobs were inserted');
        return 1;
    }, 0);
    $pdo->exec('CREATE TEMP TRIGGER check_batch_visibility AFTER INSERT ON jobs BEGIN SELECT assert_batch_hidden(); END');
    $created = $repository->createBatch('Atomic creation', $root, false, $root, null, null, [$payload, $payload]);
    check(count($other->getBatch($created['id'])['jobs']) === 2, 'Committed batch lost a job');
    $pdo->exec('DROP TRIGGER check_batch_visibility');

    [$first, $second] = array_column($created['jobs'], 'id');
    $pdo->exec(
        "CREATE TEMP TRIGGER simulate_active_job AFTER UPDATE OF status ON jobs
         WHEN NEW.id = " . $pdo->quote($second) . " AND NEW.status = 'deleting'
         BEGIN UPDATE jobs SET status = 'running' WHERE id = " . $pdo->quote($first) . "; END"
    );
    expectFailure(fn () => $repository->deleteBatch($created['id']), 'Active jobs');
    check($other->getJob($first)['status'] === 'running', 'Final deletion removed an active job');
    check($other->getJob($second)['status'] === 'deleting', 'Final deletion removed a sibling despite an active job');
}

function testPausedOrphanRecovery(Config $config, string $root): void
{
    $settings = $config->all();
    $source = "{$root}/paused-source.mkv";
    $ffmpeg = $config->ffmpegPath();
    exec(
        escapeshellarg($ffmpeg) . ' -v error -f lavfi -i color=s=32x32:r=10 -t 2 -c:v mpeg4 ' . escapeshellarg($source),
        $unused,
        $exitCode
    );
    check($exitCode === 0, 'Unable to create paused encoder fixture');
    $wrapper = "{$root}/realtime-ffmpeg";
    file_put_contents($wrapper, "#!/bin/sh\nexec " . escapeshellarg($ffmpeg) . ' -re "$@"' . "\n");
    chmod($wrapper, 0700);
    $settings['Binaries']['ffmpeg'] = $wrapper;
    $settings['Runtime']['DatabaseDsn'] = "sqlite:{$root}/orphan.sqlite";
    $settings['Runtime']['WorkerFeedbackFile'] = "{$root}/orphan-feedback.jsonl";
    $settings['Runtime']['WorkerPollIntervalMs'] = 100;
    $settings['Runtime']['WorkerIdleSleepMs'] = 250;
    (new ReflectionProperty(Config::class, 'config'))->setValue($config, $settings);

    $createRuntime = static function () use ($config): App\Runtime {
        $runtime = App\Runtime::boot();
        (new ReflectionProperty(App\Runtime::class, 'config'))->setValue($runtime, $config);
        return $runtime;
    };
    $startWorker = static function () use ($createRuntime): int {
        $pid = pcntl_fork();
        check($pid !== -1, 'Unable to fork worker');
        if ($pid === 0) {
            try {
                (new QueueWorker($createRuntime()))->run();
                exit(0);
            } catch (Throwable $error) {
                fwrite(STDERR, $error->getMessage() . PHP_EOL);
                exit(1);
            }
        }
        return $pid;
    };
    $stopWorker = static function (int $pid, int $signal): void {
        posix_kill($pid, $signal);
        pcntl_waitpid($pid, $status);
    };

    $repository = $createRuntime()->repository();
    foreach (['resume' => 'completed', 'cancel' => 'cancelled'] as $action => $expected) {
        $target = "orphan-{$action}.mkv";
        $job = $repository->createJob([
            'source_path' => $source,
            'output_folder' => $root,
            'output_file' => $target,
            'compiled_plan' => [
                'video_outputs' => [['input_id' => 'primary', 'source_stream_index' => 0, 'codec' => 'copy']],
                'options' => ['overwrite' => true],
            ],
        ]);
        $id = $job['id'];
        $read = fn () => $repository->getJob($id);
        $encoder = null;
        $worker = $startWorker();
        try {
            waitForReviewTest(fn () => $read()['worker_process_token'] !== null && is_file($read()['temporary_output_path']), 'Encoder did not start');
            $encoder = $read()['worker_pid'];
            $repository->performJobAction($id, 'pause');
            waitForReviewTest(
                fn () => ($read()['progress']['phase'] ?? null) === 'paused'
                    && preg_match('/\) T /', (string) @file_get_contents("/proc/{$encoder}/stat")) === 1,
                'Encoder did not stop'
            );
            $temporary = $read()['temporary_output_path'];
            $repository->recoverInterruptedJobs(
                static fn (): bool => throw new RuntimeException('Recovery tried to discard a live worker output'),
                static fn (): bool => throw new RuntimeException('Recovery tried to stop a live worker encoder')
            );
            $stopWorker($worker, SIGKILL);
            $worker = null;
            check(App\ProcessIdentity::read($encoder)['alive'] ?? false, 'Encoder did not survive its PHP worker');
            $worker = $startWorker();
            $repository->performJobAction($id, $action);
            waitForReviewTest(function () use ($read, $expected, $action): bool {
                $current = $read();
                check($current['status'] !== 'failed', "Recovery {$action} failed: " . ($current['error_text'] ?? 'unknown error') . ' ' . json_encode($current['result']));
                return $current['status'] === $expected;
            }, "Recovery did not honor {$action}", 20.0);
            check(!file_exists($temporary) && !file_exists($temporary . '.lock'), 'Orphan attempt was not cleaned up');
            check(is_file("{$root}/{$target}") === ($action === 'resume'), 'Recovered job published the wrong output');
        } finally {
            if ($worker !== null) {
                $stopWorker($worker, SIGTERM);
            }
            if ($encoder !== null && (App\ProcessIdentity::read($encoder)['alive'] ?? false)) {
                posix_kill($encoder, SIGKILL);
            }
        }
    }
}

$outputRoot = getenv('QUMA_REVIEW_OUTPUT_ROOT');
$root = rtrim($outputRoot ?: sys_get_temp_dir(), '/') . '/quma-review-' . bin2hex(random_bytes(8));
check(mkdir($root, 0700), 'Unable to create fixture directory');
try {
    $config = new Config();
    $settings = $config->all();
    $settings['InputRoots'] = $settings['OutputRoots'] = ['Review fixtures' => $root];
    $settings['Runtime']['DatabaseDsn'] = 'sqlite::memory:';
    (new ReflectionProperty(Config::class, 'config'))->setValue($config, $settings);
    $paths = new PathService($config);
    if ($outputRoot) {
        testTemporaryOutputRecovery($config, $paths, $root);
        echo "Mounted output recovery and retry test passed\n";
        return;
    }
    if (in_array('--no-hardlinks', $argv, true)) {
        check(!function_exists('link'), 'Run the unsupported-storage test with link() disabled');
        $source = "{$root}/source.mkv";
        touch($source);
        $job = ['source_path' => $source, 'output_folder' => $root, 'output_file' => 'target.mkv', 'compiled_plan' => []];
        $builder = new FfmpegCommandBuilder($config, $paths);
        $noHardlinksSettings = $config->all();
        foreach (['move', 'error'] as $strategy) {
            $noHardlinksSettings['OutputFileExists'] = $strategy;
            (new ReflectionProperty(Config::class, 'config'))->setValue($config, $noHardlinksSettings);
            expectFailure(fn () => $builder->build($job), 'Output folder must support hard links for move/error');
            check(glob("{$root}/.quma.*") === [], 'Failed capability check left a probe behind');
        }
        $job['compiled_plan']['options']['overwrite'] = true;
        check($builder->build($job)['output_file_exists_strategy'] === 'overwrite', 'Overwrite should not require hard links');
        $temporary = "{$root}/.quma.fallback.mkv";
        $target = "{$root}/target.mkv";
        file_put_contents($temporary, 'encoded');
        file_put_contents($target, 'existing');
        $result = [];
        $paths->finalizeVideoOutput($temporary, $target, 'overwrite', [$source], function ($target, $identity) use (&$result, $temporary): void {
            $result['pending_publication'] = [
                'temporary_path' => $temporary,
                'target' => $target,
                'identity' => $identity,
                'strategy' => 'overwrite',
            ];
        });
        check(file_get_contents($target) === 'encoded', 'Atomic overwrite without hard links failed');
        $recovered = $paths->recoveredPublication(['temporary_output_path' => $temporary, 'result' => $result]);
        check(($recovered['publication_conflict'] ?? null) === $target, 'Recovery trusted a bare inode after overwrite');
        echo "Hardlink capability failure test passed\n";
        return;
    }
    testOutputFinalization($paths, $config, $root);
    testTemplatesAndBatches($config, $paths, $root);
    testProgress();
    testCrashAfterPublication(clone $config, $root);
    testDeleteConflictedOutputs($config, $paths, $root);
    testBatchDeletionIsolation(clone $config, $root);
    testPausedOrphanRecovery(clone $config, $root);
    testTemporaryOutputRecovery($config, $paths, $root);
    echo "PullRequestReviewTest passed\n";
} finally {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        $path = $entry->getPathname();
        $entry->isDir() && !$entry->isLink() ? rmdir($path) : unlink($path);
    }
    rmdir($root);
}
