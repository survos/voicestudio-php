<?php

declare(strict_types=1);

namespace Survos\VoiceStudio\Tests;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Survos\VoiceStudio\Exception\AuthenticationException;
use Survos\VoiceStudio\Exception\BusyException;
use Survos\VoiceStudio\Exception\ModelLicenseException;
use Survos\VoiceStudio\Model\SpeechRequest;
use Survos\VoiceStudio\VoiceStudioClient;

final class VoiceStudioClientTest extends TestCase
{
    private function client(Response $response, ?RequestInterface &$sent = null): VoiceStudioClient
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request) use (&$sent, $response): Response {
                $sent = $request;

                return $response;
            }
        );

        return new VoiceStudioClient($http, 'https://example.test/api/', 'test-key');
    }

    public function testSpeechPreservesZeroAndBinary(): void
    {
        $client = $this->client(new Response(body: "RIFF\0"), $request);
        $audio = $client->generate(new SpeechRequest('Hello', 'speaker', seed: 0, emotion: [0.0, 1.0]));
        self::assertSame("RIFF\0", (string) $audio);
        self::assertSame('https://example.test/api/generate', (string) $request->getUri());
        self::assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        $form = (string) $request->getBody();
        self::assertMatchesRegularExpression('/name="seed".*?\r\n\r\n0\r\n/s', $form);
        self::assertStringContainsString('[0,1]', $form);
        self::assertStringNotContainsString('name="speed"', $form);
    }

    public function testReferenceUploadWithBrokerAndTakeId(): void
    {
        $client = $this->client(new Response(200, ['X-Audio-Id' => 'take']), $request);
        $response = $client->withBroker('film', 120)->generateResponse(
            new SpeechRequest('Hello', referenceText: 'Reference.'), __DIR__.'/../LICENSE.md',
        );
        self::assertSame('take', $response->getHeaderLine('X-Audio-Id'));
        self::assertSame('film', $request->getHeaderLine('X-Broker-Client'));
        self::assertSame('120', $request->getHeaderLine('X-Broker-Wait'));
        self::assertStringContainsString('name="ref_audio"', (string) $request->getBody());
        self::assertStringContainsString('Reference.', (string) $request->getBody());
    }

    public function testDesignMetadataAndPresetSpeech(): void
    {
        $client = $this->client(new Response(body: '{"id":"p","name":"Actor","kind":"design"}'), $request);
        $client->designVoice('Actor', 'female', states: ['Gender' => 'female'], personality: 'Warm');
        self::assertStringContainsString('{"Gender":"female"}', (string) $request->getBody());
        self::assertStringContainsString('Warm', (string) $request->getBody());
        $client = $this->client(new Response(body: 'ID3'), $request);
        self::assertSame('ID3', (string) $client->speech('Hello', 'kitten', 'a', ['seed' => 0]));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(0, json_decode((string) $request->getBody(), true)['seed']);
    }

    public function testImportRewindsInspectedArchive(): void
    {
        $zip = Utils::streamFor("PK\0data");
        $zip->getContents();
        $client = $this->client(new Response(body: '{"profile_id":"new"}'), $request);
        self::assertSame('new', $client->importPersona($zip)['profile_id']);
        self::assertStringContainsString('filename="profile.ovsvoice"', (string) $request->getBody());
        self::assertStringContainsString("PK\0data", (string) $request->getBody());
    }

    public function testBusyIsNotRetried(): void
    {
        try {
            $this->client(new Response(429, ['Retry-After' => '17']))->health();
            self::fail('Expected a busy response.');
        } catch (BusyException $e) {
            self::assertSame(17, $e->retryAfter);
        }
    }

    public function testLicenseFailureIsDistinctFromCredentials(): void
    {
        $response = new Response(403, body: '{"detail":{"code":"model_licence_required","models":[{"repo_id":"org/model"}]}}');
        try {
            $this->client($response)->generate(new SpeechRequest('Hello'));
            self::fail('Expected a model license error.');
        } catch (ModelLicenseException $e) {
            self::assertSame(['org/model'], $e->repositories());
        }
        $this->expectException(AuthenticationException::class);
        $this->client(new Response(403))->health();
    }

    public function testTranscriptRequestsBothTimings(): void
    {
        $this->client(new Response(body: '{"text":"okay"}'), $request)->transcribe(__DIR__.'/../LICENSE.md');
        self::assertSame(2, substr_count((string) $request->getBody(), 'name="timestamp_granularities[]"'));
    }

    public function testLicenseStatusIsReportedSeparatelyFromHealth(): void
    {
        $http = $this->createStub(ClientInterface::class);
        $http->method('sendRequest')->willReturn(
            new Response(body: '{"status":"ok","version":"0.6.1"}'),
            new Response(body: '{"tts":{"active_model":"corp/model"}}'),
            new Response(body: '{"required":true,"accepted":false,"state":"pending"}'),
        );
        $status = (new VoiceStudioClient($http))->status();
        self::assertSame('ok', $status->status);
        self::assertSame('model_licence_required', $status->error);
    }
}
