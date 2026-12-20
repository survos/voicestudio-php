# survos/voicestudio-php

A PHP 8.4+ PSR-18 client for [VoiceStudio](https://voicestudio.sh/docs/local-api). It uses the native API for profiles, portable personas, speech and cleanup, and VoiceStudio's OpenAI-compatible transcription endpoint for Whisper. The [Symfony bundle](https://github.com/survos/voicestudio-bundle) adds named services, cache and configuration.

```sh
composer require survos/voicestudio-php symfony/http-client
```

```php
use Survos\VoiceStudio\Model\SpeechRequest;
use Survos\VoiceStudio\VoiceStudioClient;

$studio = VoiceStudioClient::create(); // http://127.0.0.1:3900
$status = $studio->status();
foreach ($studio->profiles() as $profile) {
    printf("%s %s %s\n", $profile->id, $profile->kind, $profile->name);
}

$wav = $studio->generate(new SpeechRequest(
    text: 'This is a short audio test.',
    engine: 'omnivoice',
    instructions: 'female, adult',
    language: 'English',
    seed: 42,
));
file_put_contents('speech.wav', (string) $wav);
$transcript = $studio->transcribe('speech.wav', 'en');
echo $transcript['text'];
```

For a saved voice use `profileId: $profile->id` and omit design instructions. To select a remote server explicitly, use `VoiceStudioClient::create($baseUri, $apiKey)`. Bearer authentication is optional on loopback. To supply an existing PSR-18 transport use `new VoiceStudioClient($http, $baseUri, $apiKey)`. Choose a transport timeout that accommodates model loading.

## Portable voices

```php
use GuzzleHttp\Psr7\Utils;

// Keep a seekable copy for inspection and import. Treat it as private audio.
$bundle = Utils::streamFor((string) $source->exportPersona($id));
$summary = $target->inspectPersona($bundle);
if ($summary['preview_only'] || $summary['schema_version_ahead']) {
    throw new RuntimeException('Review this voice package before installing.');
}
$result = $target->importPersona($bundle);
$replica = $target->profile($result['profile_id']);
```

Each import creates a new local ID. Reconcile existing replicas before retrying. Check approved audio and lock state separately. The client rewinds seekable streams before sending them.

| Methods | Endpoints |
| --- | --- |
| openApi, health, engines, modelLicense | GET /openapi.json, /health, /engines, /models/licenses/acceptance/{repo_id} |
| status | Combines health, active TTS engine and, where available, its model license state |
| profiles, profile | GET /profiles, /profiles/{profile_id} |
| cloneVoice, designVoice, lockProfile | POST /profiles, /profiles/{profile_id}/lock |
| exportPersona, inspectPersona, importPersona | POST /personas/export/{profile_id}, /personas/inspect, /personas/import |
| generate, cleanAudio, transcribe | POST /generate, /clean-audio, /v1/audio/transcriptions |

Audio and archive responses are PSR-7 streams. Profile, speech request and status objects are typed. Other JSON endpoints return associative arrays. The SDK covers this subset of the OpenAPI surface. It does not schedule jobs, retry writes, or manage S3.

## Operational errors

Catch `Survos\VoiceStudio\Exception\BusyException` for 429/503 and use its nullable `retryAfter` seconds to schedule a retry. A 403 with code `model_licence_required` throws `ModelLicenseException`. Its `repositories()` identifies models requiring review. Report these to the operator. Other 401/403 responses throw `AuthenticationException`. All extend `ApiException` with status and decoded details. Keep response details private. Transport failures use PSR-18 exceptions.

## Tests

Run `vendor/bin/phpunit` in the standalone checkout. Set `VOICESTUDIO_URL` and optionally `VOICESTUDIO_API_KEY` for a read-only contract test. It validates paths, verbs, form fields and required parameters against the server's own OpenAPI document. No model runs or profile changes occur during the suite.

From the monorepo root run both packages together with

```sh
VOICESTUDIO_URL=http://127.0.0.1:3900 vendor/bin/phpunit lib/voicestudio-php/tests bu/voicestudio-bundle/tests
```

## Casting and GPU brokers

Use `profileAudio($id)` for a preview. Pass `states` and `personality` to `designVoice()` for editable designs. For a lock, call `generateResponse($request)` and pass its `X-Audio-Id` header to `lockProfile()`. The optional second argument accepts a local reference file. Set `referenceText` or `presetVoice` on SpeechRequest where applicable. For encoded preset output, `speech($text, $model, $voice, $options)` uses the local /v1/audio/speech route.

For the Survos GPU broker, `withBroker('worker-name', 60)` returns a separate client with broker headers. Call `brokerHealth()` only when supported. Direct VoiceStudio installations can return 404.
