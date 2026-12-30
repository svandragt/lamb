<?php

namespace Lamb\StandardSite;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class GuardedOAuthHttpClient implements ClientInterface
{
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $headers[] = $name . ': ' . $value;
            }
        }
        $result = \Lamb\Http\fetch_guarded((string) $request->getUri(), [
            'method' => $request->getMethod(),
            'headers' => $headers,
            'content' => (string) $request->getBody(),
            'https_only' => true,
            'max_bytes' => 1048576,
            'timeout' => 8,
        ], 0);
        if ($result === null) {
            throw new class ('AT Protocol request failed.') extends \RuntimeException implements ClientExceptionInterface {
            };
        }

        $response = new Response($result['status'], [], $result['body']);
        foreach ($result['headers'] as $line) {
            if (str_starts_with($line, 'HTTP/')) {
                $response = new Response($result['status'], [], $result['body']);
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $response = $response->withAddedHeader($name, trim($value));
            }
        }
        return $response;
    }
}
