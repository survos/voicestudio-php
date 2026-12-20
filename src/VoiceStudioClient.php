<?php

declare(strict_types=1);

namespace Survos\VoiceStudio;

use GuzzleHttp\Psr7\MultipartStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Survos\VoiceStudio\Exception\ApiException;
use Survos\VoiceStudio\Exception\AuthenticationException;
use Survos\VoiceStudio\Exception\BusyException;
use Survos\VoiceStudio\Exception\ModelLicenseException;
use Survos\VoiceStudio\Model\Profile;
use Survos\VoiceStudio\Model\ServerStatus;
use Survos\VoiceStudio\Model\SpeechRequest;

final readonly class VoiceStudioClient
{
    public const string LOCAL = 'http://127.0.0.1:3900';

    public function __construct(
        private ClientInterface $http,
        private string $baseUri = self::LOCAL,
        #[\SensitiveParameter] private ?string $apiKey = null,
        private ?string $brokerClient = null,
        private int $brokerWait = 60,
    ) {
        $url = parse_url($baseUri);
        if (!isset($url['host']) || !in_array($url['scheme'] ?? '', ['http', 'https'], true)
            || isset($url['user']) || isset($url['query']) || isset($url['fragment'])) {
            throw new \InvalidArgumentException('Expected an HTTP(S) base URI without credentials, query or fragment.');
        }
    }

    public static function create(
        string $baseUri = self::LOCAL,
        #[\SensitiveParameter] ?string $apiKey = null,
        ?ClientInterface $http = null,
    ): self {
        return new self($http ?? Psr18ClientDiscovery::find(), $baseUri, $apiKey);
    }

    public function withBroker(string $client, int $wait = 60): self
    {
        return new self($this->http, $this->baseUri, $this->apiKey, $client, $wait);
    }

    public function brokerHealth(): array
    {
        return $this->json('GET', '/broker/health');
    }

    public function profileAudio(string $id): StreamInterface
    {
        return $this->send('GET', '/profiles/'.$this->id($id).'/audio')->getBody();
    }

    public function openApi(): array
    {
        return $this->json('GET', '/openapi.json');
    }

    public function health(): array
    {
        return $this->json('GET', '/health');
    }

    public function engines(): array
    {
        return $this->json('GET', '/engines');
    }

    public function modelLicense(string $repository): array
    {
        $path = implode('/', array_map($this->id(...), explode('/', $repository)));

        return $this->json('GET', '/models/licenses/acceptance/'.$path);
    }

    /** Report observed state only. A healthy server may still reject a particular render. */
    public function status(): ServerStatus
    {
        $health = $this->health();
        $tts = $this->engines()['tts'] ?? [];
        $engine = $tts['active'] ?? $health['engine'] ?? null;
        $model = $tts['active_model'] ?? null;
        $backend = array_find($tts['backends'] ?? [], static fn (array $row) => ($row['id'] ?? null) === $engine);
        $license = null;
        if (is_string($model) && preg_match('~^[\w.-]+/[\w.-]+$~D', $model)) {
            try {
                $license = $this->modelLicense($model);
            } catch (ApiException $e) {
                if (404 !== $e->status) {
                    throw $e;
                }
            }
        }

        return new ServerStatus(
            $health['status'] ?? 'unknown', $health['version'] ?? null, $health['device'] ?? null,
            $engine, $model, $backend['available'] ?? null, $license['state'] ?? null,
            ($license['required'] ?? false) && false === ($license['accepted'] ?? null) ? 'model_licence_required' : null,
        );
    }

    /** @return list<Profile> */
    public function profiles(): array
    {
        return array_map(Profile::fromArray(...), $this->json('GET', '/profiles'));
    }

    public function profile(string $id): Profile
    {
        return Profile::fromArray($this->json('GET', '/profiles/'.$this->id($id)));
    }

    public function cloneVoice(string $name, string $audioPath, string $transcript, string $language = 'Auto'): Profile
    {
        return Profile::fromArray($this->json('POST', '/profiles', $this->form([
            'kind' => 'clone', 'name' => $name, 'ref_text' => $transcript, 'language' => $language,
        ], $this->upload('ref_audio', $audioPath))));
    }

    public function designVoice(string $name, string $instructions, ?int $seed = null, string $language = 'Auto', ?array $states = null, ?string $personality = null): Profile
    {
        return Profile::fromArray($this->json('POST', '/profiles', $this->form([
            'kind' => 'design', 'name' => $name, 'instruct' => $instructions, 'language' => $language, 'seed' => $seed,
            'vd_states' => null === $states ? null : json_encode((object) $states, JSON_THROW_ON_ERROR),
            'personality' => $personality,
        ])));
    }

    public function lockProfile(string $id, string $historyId, ?int $seed = null): array
    {
        return $this->json('POST', '/profiles/'.$this->id($id).'/lock', http_build_query([
            'history_id' => $historyId, 'seed' => $seed,
        ]));
    }

    public function exportPersona(string $id, bool $includeReference = true): StreamInterface
    {
        $path = '/personas/export/'.$this->id($id).'?include_reference='.($includeReference ? 'true' : 'false');

        return $this->send('POST', $path)->getBody();
    }

    public function inspectPersona(StreamInterface $bundle): array
    {
        return $this->json('POST', '/personas/inspect', $this->personaForm($bundle));
    }

    /** Creates a new profile on every successful call. */
    public function importPersona(StreamInterface $bundle): array
    {
        return $this->json('POST', '/personas/import', $this->personaForm($bundle));
    }

    public function generate(SpeechRequest $request): StreamInterface
    {
        return $this->generateResponse($request)->getBody();
    }

    /** @param SpeechRequest|array<string, scalar|null> $request Native WAV and X-Audio-Id for locking a take. */
    public function generateResponse(SpeechRequest|array $request, ?string $referencePath = null): ResponseInterface
    {
        $fields = $request instanceof SpeechRequest ? $request->fields() : $request;
        foreach ($fields as $name => $value) {
            if ('ref_audio' === $name || (null !== $value && !is_scalar($value))) {
                throw new \InvalidArgumentException('Expected scalar speech fields and a separate reference path.');
            }
            if (is_bool($value)) {
                $fields[$name] = $value ? 'true' : 'false';
            }
        }
        $parts = null === $referencePath ? [] : [$this->upload('ref_audio', $referencePath)];

        return $this->send('POST', '/generate', $this->form($fields, ...$parts));
    }

    public function speech(string $text, string $model, string $voice, array $options = []): StreamInterface
    {
        $body = json_encode(['input' => $text, 'model' => $model, 'voice' => $voice] + $options, JSON_THROW_ON_ERROR);

        return $this->send('POST', '/v1/audio/speech', $body, 'application/json')->getBody();
    }

    public function cleanAudio(string $path): StreamInterface
    {
        return $this->send('POST', '/clean-audio', $this->form([], $this->upload('audio', $path)))->getBody();
    }

    public function transcribe(string $path, ?string $language = null, string $model = 'whisper-1'): array
    {
        return $this->json('POST', '/v1/audio/transcriptions', $this->form([
            'model' => $model, 'language' => $language, 'response_format' => 'verbose_json',
            'timestamp_granularities[]' => ['segment', 'word'],
        ], $this->upload('file', $path)));
    }

    private function id(string $id): string
    {
        if (in_array(trim($id), ['', '.', '..'], true)) {
            throw new \InvalidArgumentException('Invalid profile ID.');
        }

        return rawurlencode($id);
    }

    private function personaForm(StreamInterface $bundle): MultipartStream
    {
        if ($bundle->isSeekable()) {
            $bundle->rewind();
        }

        return $this->form([], ['name' => 'file', 'filename' => 'profile.ovsvoice', 'contents' => $bundle]);
    }

    private function upload(string $name, string $path): array
    {
        return ['name' => $name, 'filename' => basename($path), 'contents' => Utils::tryFopen($path, 'rb')];
    }

    private function form(array $fields, array ...$parts): MultipartStream
    {
        foreach ($fields as $name => $values) {
            foreach ((array) $values as $value) {
                $parts[] = ['name' => $name, 'contents' => (string) $value];
            }
        }

        return new MultipartStream($parts);
    }

    private function json(string $method, string $path, MultipartStream|string|null $body = null): array
    {
        $response = $this->send($method, $path, $body);
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \UnexpectedValueException('Expected a JSON object or list from VoiceStudio.');
        }

        return $data;
    }

    private function send(string $method, string $path, MultipartStream|string|null $body = null, string $contentType = 'application/x-www-form-urlencoded'): ResponseInterface
    {
        $headers = [];
        if (null !== $this->brokerClient && 'POST' === $method) {
            $headers['X-Broker-Client'] = $this->brokerClient;
            $headers['X-Broker-Wait'] = (string) $this->brokerWait;
        }
        if (null !== $this->apiKey && '' !== $this->apiKey) {
            $headers['Authorization'] = 'Bearer '.$this->apiKey;
        }
        if ($body instanceof MultipartStream) {
            $headers['Content-Type'] = 'multipart/form-data; boundary='.$body->getBoundary();
        } elseif (is_string($body)) {
            $headers['Content-Type'] = $contentType;
        }

        $response = $this->http->sendRequest(new Request($method, rtrim($this->baseUri, '/').$path, $headers, $body));
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return $response;
        }

        $details = json_decode((string) $response->getBody(), true);
        $exception = match ($status) {
            401 => AuthenticationException::class,
            403 => 'model_licence_required' === ($details['detail']['code'] ?? null)
                ? ModelLicenseException::class : AuthenticationException::class,
            429, 503 => BusyException::class,
            default => ApiException::class,
        };
        $retry = $response->getHeaderLine('Retry-After');
        throw new $exception($status, is_numeric($retry) ? (int) $retry : null, is_array($details) ? $details : null, $method.' '.$path);
    }
}
