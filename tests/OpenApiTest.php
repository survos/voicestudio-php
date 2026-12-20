<?php

declare(strict_types=1);

namespace Survos\VoiceStudio\Tests;

use PHPUnit\Framework\TestCase;
use Survos\VoiceStudio\Model\SpeechRequest;
use Survos\VoiceStudio\VoiceStudioClient;

final class OpenApiTest extends TestCase
{
    public function testLiveContractAndDiscovery(): void
    {
        if (!$uri = getenv('VOICESTUDIO_URL')) {
            self::markTestSkipped('Set VOICESTUDIO_URL to run the live contract test.');
        }
        $client = VoiceStudioClient::create($uri, getenv('VOICESTUDIO_API_KEY') ?: null);
        $spec = $client->openApi();
        foreach (['/health', '/engines', '/profiles', '/profiles/{profile_id}', '/profiles/{profile_id}/audio', '/models/licenses/acceptance/{repo_id}'] as $route) {
            self::assertArrayHasKey('get', $spec['paths'][$route], $route);
        }
        $speech = new SpeechRequest('test', 'id', 'engine', 'English', 0, 1.0, [0.0], 'adult', 'calm', 0.1, 8, 'preset', 'reference');
        $forms = [
            '/generate' => [...array_keys($speech->fields()), 'ref_audio'],
            '/profiles' => ['kind', 'name', 'language', 'instruct', 'seed', 'ref_text', 'ref_audio', 'vd_states', 'personality'],
            '/profiles/{profile_id}/lock' => ['history_id', 'seed'],
            '/clean-audio' => ['audio'],
            '/personas/import' => ['file'],
            '/personas/inspect' => ['file'],
            '/v1/audio/transcriptions' => ['file', 'model', 'language', 'response_format', 'timestamp_granularities[]'],
        ];
        foreach ($forms as $route => $fields) {
            $type = str_ends_with($route, '/lock') ? 'application/x-www-form-urlencoded' : 'multipart/form-data';
            $schema = $spec['paths'][$route]['post']['requestBody']['content'][$type]['schema'];
            $form = $spec['components']['schemas'][basename($schema['$ref'])];
            self::assertSame([], array_diff($fields, array_keys($form['properties'])), $route);
            self::assertSame([], array_diff($form['required'] ?? [], $fields), $route);
        }
        self::assertArrayHasKey('post', $spec['paths']['/v1/audio/speech']);
        $export = $spec['paths']['/personas/export/{profile_id}']['post'];
        self::assertContains('include_reference', array_column($export['parameters'], 'name'));
        self::assertSame($spec['info']['version'], $client->status()->version);
        $profiles = $client->profiles();
        if ($profiles) {
            self::assertSame($profiles[0]->id, $client->profile($profiles[0]->id)->id);
        }
    }
}
