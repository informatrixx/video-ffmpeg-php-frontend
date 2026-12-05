<?php

declare(strict_types=1);

require_once __DIR__ . '/../shared/app/bootstrap.php';

$runtime = app_runtime();
$schema = $runtime->templateEngine()->buildDefaultSchema();
$analysis = [
    'file' => '/tmp/example.mkv',
    'file_name' => 'example.mkv',
    'base_name' => 'example',
    'type' => 'video',
    'info' => ['title' => null],
    'streams' => [
        'video' => [[
            'stream_index' => 0,
            'codec' => ['name' => 'hevc', 'name_uc' => 'HEVC'],
            'width' => 1920,
            'height' => 1080,
        ]],
        'audio' => [[
            'stream_index' => 1,
            'codec' => ['name' => 'eac3', 'name_uc' => 'EAC3'],
            'language' => ['short' => 'deu', 'human' => 'Deutsch'],
            'channels' => ['count' => 6, 'layout' => '5.1'],
            'disposition' => [],
        ]],
        'subtitle' => [],
    ],
];

$result = $runtime->templateEngine()->simulate($analysis, $schema, 'standard');
$outputs = $result['plan']['audio_outputs'];

if (count($outputs) !== 2 || $outputs[0]['codec'] !== 'copy' || $outputs[1]['codec'] !== 'libfdk_aac') {
    throw new RuntimeException('E-AC-3 dual output rule failed');
}
if ($outputs[0]['title'] !== 'Deutsch (5.1)') {
    throw new RuntimeException('Copy title does not use source channel metadata');
}
if (($result['trace'][1]['rule_id'] ?? null) !== 'german-ac3-eac3-dual') {
    throw new RuntimeException('Expected E-AC-3 rule was not selected');
}

echo "TemplateEngineTest passed\n";
