<?php

declare(strict_types=1);

namespace App;

final class FfmpegCapabilities
{
    private Config $config;
    private ?array $encoders = null;

    public function __construct(Config $config) { $this->config = $config; }

    public function videoCodecs(): array
    {
        return $this->available($this->videoDefinitions());
    }

    public function audioCodecs(): array
    {
        return $this->available($this->audioDefinitions());
    }

    public function hasVideoCodec(string $codec): bool { return isset($this->videoCodecs()[$codec]); }
    public function hasAudioCodec(string $codec): bool { return isset($this->audioCodecs()[$codec]); }

    public function streamCodecs(): array
    {
        return [
            'video' => [
                'h264' => 'AVC / H.264', 'hevc' => 'HEVC / H.265', 'av1' => 'AV1', 'vp9' => 'VP9',
                'mpeg2video' => 'MPEG-2 Video', 'mpeg4' => 'MPEG-4 Part 2', 'vc1' => 'VC-1', 'prores' => 'ProRes',
            ],
            'audio' => [
                'ac3' => 'AC-3', 'eac3' => 'E-AC-3', 'truehd' => 'TrueHD', 'dts' => 'DTS', 'dca' => 'DTS',
                'aac' => 'AAC', 'opus' => 'Opus', 'flac' => 'FLAC', 'vorbis' => 'Vorbis', 'mp3' => 'MP3', 'pcm_s16le' => 'PCM',
            ],
            'subtitle' => ['subrip' => 'SubRip / SRT', 'ass' => 'ASS/SSA', 'hdmv_pgs_subtitle' => 'PGS', 'dvd_subtitle' => 'DVD Subtitle'],
        ];
    }

    private function available(array $definitions): array
    {
        $encoders = $this->encoders();
        return array_filter($definitions, static fn (array $definition, string $codec): bool => $codec === 'copy' || isset($encoders[$codec]), ARRAY_FILTER_USE_BOTH);
    }

    private function encoders(): array
    {
        if ($this->encoders !== null) return $this->encoders;
        $output = []; $code = 1;
        exec(escapeshellarg($this->config->ffmpegPath()) . ' -hide_banner -encoders 2>/dev/null', $output, $code);
        $this->encoders = [];
        if ($code === 0) foreach ($output as $line) if (preg_match('/^\s*[A-Z\.]{6}\s+(\S+)/', $line, $match) === 1) $this->encoders[$match[1]] = true;
        return $this->encoders;
    }

    private function videoDefinitions(): array
    {
        $presets = ['ultrafast'=>'Ultrafast','superfast'=>'Superfast','veryfast'=>'Veryfast','faster'=>'Faster','fast'=>'Fast','medium'=>'Medium','slow'=>'Slow','slower'=>'Slower','veryslow'=>'Veryslow'];
        return [
            'copy'=>['name'=>'Copy'],
            'libx264'=>['name'=>'AVC / H.264 (x264)','modes'=>['crf'=>['name'=>'CRF','default'=>23],'bitrate'=>['name'=>'Bitrate','default'=>'2500k']], 'presets'=>$presets, 'profiles'=>[''=>'Auto','baseline'=>'Baseline','main'=>'Main','high'=>'High','high10'=>'High 10-bit'], 'tunes'=>[''=>'Auto','film'=>'Film','grain'=>'Grain','animation'=>'Animation','zerolatency'=>'Zero latency']],
            'libx265'=>['name'=>'HEVC / H.265 (x265)','modes'=>['crf'=>['name'=>'CRF','default'=>23],'bitrate'=>['name'=>'Bitrate','default'=>'1500k']], 'presets'=>$presets, 'profiles'=>[''=>'Auto','main'=>'Main','main10'=>'Main 10-bit','main12'=>'Main 12-bit'], 'tunes'=>[''=>'Auto','grain'=>'Grain','animation'=>'Animation','fastdecode'=>'Fast decode']],
            'libsvtav1'=>['name'=>'AV1 / SVT-AV1','modes'=>['crf'=>['name'=>'CRF','default'=>30],'bitrate'=>['name'=>'Bitrate','default'=>'1500k']], 'presets'=>['-2'=>'-2 (langsamste)','0'=>'0','4'=>'4','6'=>'6','8'=>'8','10'=>'10','13'=>'13 (schnellste)'], 'profiles'=>[''=>'Auto'], 'tunes'=>[''=>'Auto']],
            'libaom-av1'=>['name'=>'AV1 / libaom (fortgeschritten)','modes'=>['crf'=>['name'=>'CRF','default'=>32],'bitrate'=>['name'=>'Bitrate','default'=>'1500k']], 'presets'=>['0'=>'0 (beste Qualität)','2'=>'2','4'=>'4','6'=>'6','8'=>'8 (schnellste)'], 'preset_option'=>'cpu-used', 'profiles'=>[''=>'Auto'], 'tunes'=>[''=>'Auto']],
            'libvpx-vp9'=>['name'=>'VP9','modes'=>['crf'=>['name'=>'CRF','default'=>32],'bitrate'=>['name'=>'Bitrate','default'=>'1500k']], 'presets'=>['0'=>'0 (langsam)','2'=>'2','4'=>'4','6'=>'6','8'=>'8 (schnell)'], 'preset_option'=>'cpu-used', 'profiles'=>[''=>'Auto','0'=>'Profile 0','2'=>'Profile 2'], 'tunes'=>[''=>'Auto']],
        ];
    }

    private function audioDefinitions(): array
    {
        $common = ['32k','48k','64k','80k','96k','112k','128k','160k','192k','224k','256k','320k','384k','448k','512k','640k'];
        return [
            'copy'=>['name'=>'Copy'],
            'libfdk_aac'=>['name'=>'Fraunhofer FDK AAC','profiles'=>['aac_low'=>'AAC-LC','aac_he'=>'HE-AAC','aac_he_v2'=>'HE-AACv2'],'bitrates'=>$common,'samplerates'=>[32000,44100,48000],'channels'=>['1'=>'Mono','2'=>'Stereo','dpl'=>'Dolby Pro Logic II','6'=>'5.1','8'=>'7.1']],
            'aac'=>['name'=>'AAC (FFmpeg)','profiles'=>['aac_low'=>'AAC-LC','aac_he'=>'HE-AAC','aac_he_v2'=>'HE-AACv2','aac_ld'=>'AAC-LD'],'bitrates'=>$common,'samplerates'=>[32000,44100,48000],'channels'=>['1'=>'Mono','2'=>'Stereo','dpl'=>'Dolby Pro Logic II','6'=>'5.1','8'=>'7.1']],
            'libopus'=>['name'=>'Opus','profiles'=>[],'bitrates'=>['48k','64k','80k','96k','128k','160k','192k','256k'],'samplerates'=>[48000],'channels'=>['1'=>'Mono','2'=>'Stereo','6'=>'5.1','8'=>'7.1']],
            'flac'=>['name'=>'FLAC (lossless)','profiles'=>[],'bitrates'=>[],'samplerates'=>[44100,48000,96000],'channels'=>['1'=>'Mono','2'=>'Stereo','6'=>'5.1','8'=>'7.1']],
            'ac3'=>['name'=>'AC-3','profiles'=>[],'bitrates'=>['96k','128k','192k','256k','384k','448k','640k'],'samplerates'=>[32000,44100,48000],'channels'=>['1'=>'Mono','2'=>'Stereo','6'=>'5.1']],
            'eac3'=>['name'=>'E-AC-3','profiles'=>[],'bitrates'=>['96k','128k','192k','256k','384k','448k','640k'],'samplerates'=>[32000,44100,48000],'channels'=>['1'=>'Mono','2'=>'Stereo','6'=>'5.1','8'=>'7.1']],
            'libvorbis'=>['name'=>'Vorbis','profiles'=>[],'bitrates'=>['64k','96k','128k','160k','192k','256k','320k'],'samplerates'=>[44100,48000],'channels'=>['1'=>'Mono','2'=>'Stereo','6'=>'5.1','8'=>'7.1']],
        ];
    }
}
