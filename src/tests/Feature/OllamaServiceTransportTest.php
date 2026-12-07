<?php

namespace Tests\Feature;

use App\Services\BackOffice\OllamaService;
use Exception;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OllamaServiceTransportTest extends TestCase
{
    private const ENDPOINT = 'http://ollama.test:11434/api/generate';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_ollama_generate_preserves_request_options_and_extracts_fenced_json(): void
    {
        $options = [];
        Http::globalMiddleware(function ($handler) use (&$options) {
            return function ($request, $requestOptions) use ($handler, &$options) {
                $options = $requestOptions;

                return $handler($request, $requestOptions);
            };
        });
        Http::fake([
            self::ENDPOINT => Http::response([
                'response' => "\x60\x60\x60json\n{\"title\":\"A drowned city\"}\n\x60\x60\x60",
                'done' => true,
            ]),
        ]);

        $result = app(OllamaService::class)->generate(
            OllamaService::PROMPT_FOUNDATION,
            'http://ollama.test:11434',
            'qwen3:4b',
            'Build from {{idea}}.',
            ['idea' => 'A map to a drowned city'],
            100,
            30,
        );

        $this->assertSame('A drowned city', $result['title']);
        $this->assertEquals(30, $options['timeout']);
        $this->assertEquals(OllamaService::DEFAULT_API_CONNECT_TIMEOUT_SECONDS, $options['connect_timeout']);
        Http::assertSent(fn ($request) => $request->url() === self::ENDPOINT
            && $request->method() === 'POST'
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('Content-Type', 'application/json')
            && $request['model'] === 'qwen3:4b'
            && $request['stream'] === false
            && $request['options']['num_predict'] === 100
            && str_contains($request['prompt'], 'A map to a drowned city')
            && ! $request->hasHeader('Authorization'));
        Http::assertSentCount(1);
    }

    public function test_a_missing_model_preserves_the_provider_status_and_error_without_retrying(): void
    {
        Http::fake([
            self::ENDPOINT => Http::sequence()
                ->push(['error' => "model 'qwen3:4b' not found"], 404)
                ->push(['response' => '{"title":"Unexpected retry"}', 'done' => true]),
        ]);

        try {
            app(OllamaService::class)->sendPostRequest(
                OllamaService::PROMPT_FOUNDATION,
                self::ENDPOINT,
                'qwen3:4b',
                'Return only JSON.',
                null,
                30,
            );

            $this->fail('Expected the provider error to propagate.');
        } catch (Exception $exception) {
            $this->assertSame(404, $exception->getCode());
            $this->assertSame(['error' => "model 'qwen3:4b' not found"], json_decode($exception->getMessage(), true));
        }

        Http::assertSentCount(1);
    }
}
