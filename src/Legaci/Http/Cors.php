<?php

namespace Legaci\Http;

use Legaci\Config\Repository;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets browsers on other origins call the API, set in config/cors.php:
 *
 *     'origins' => ['https://app.example.com', 'https://*.example.com'],
 *
 * The HTTP kernel answers preflight requests before routing and adds the
 * headers to every response, errors included, so a browser can read a 401
 * or 422 too. With no origins, CORS is off. "*" allows any origin; with
 * credentials on, the request's origin is echoed instead, as browsers
 * require.
 */
final class Cors
{
    public function __construct(private Repository $config)
    {
    }

    public function isPreflight(Request $request): bool
    {
        return $request->isMethod('OPTIONS')
            && $request->headers->has('Origin')
            && $request->headers->has('Access-Control-Request-Method')
            && $this->origins() !== [];
    }

    /**
     * The answer to a preflight request: 204 with what the actual request
     * may do, or without CORS headers when the origin isn't allowed.
     */
    public function preflight(Request $request): Response
    {
        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->setVary(['Origin', 'Access-Control-Request-Method', 'Access-Control-Request-Headers']);

        if (($origin = $this->allowedOrigin($request)) === null) {
            return $response;
        }

        $headers = $this->config->get('cors.headers', ['Accept', 'Authorization', 'Content-Type']);

        $response->headers->add([
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Methods' => implode(', ', $this->config->get('cors.methods', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'])),
            'Access-Control-Allow-Headers' => $headers === ['*'] ? (string) $request->headers->get('Access-Control-Request-Headers') : implode(', ', $headers),
            'Access-Control-Max-Age' => (string) $this->config->get('cors.max_age', 600),
        ]);

        return $this->withCredentials($response);
    }

    /**
     * Add the CORS headers for an actual request's response.
     */
    public function decorate(Request $request, Response $response): Response
    {
        if ($this->origins() === [] || ! $request->headers->has('Origin')) {
            return $response;
        }

        $response->setVary(['Origin'], replace: false);

        if (($origin = $this->allowedOrigin($request)) !== null) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);

            if (($exposed = $this->config->get('cors.exposed_headers', [])) !== []) {
                $response->headers->set('Access-Control-Expose-Headers', implode(', ', $exposed));
            }

            $this->withCredentials($response);
        }

        return $response;
    }

    private function allowedOrigin(Request $request): ?string
    {
        $origin = (string) $request->headers->get('Origin');

        foreach ($this->origins() as $allowed) {
            if ($allowed === '*') {
                return $this->config->get('cors.credentials', false) ? $origin : '*';
            }

            // "*" in an origin stands for subdomains: https://*.example.com.
            $pattern = '#^'.str_replace('\*', '[a-z0-9-]+(\.[a-z0-9-]+)*', preg_quote(strtolower($allowed), '#')).'$#';

            if (preg_match($pattern, strtolower($origin))) {
                return $origin;
            }
        }

        return null;
    }

    private function withCredentials(Response $response): Response
    {
        if ($this->config->get('cors.credentials', false)) {
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
        }

        return $response;
    }

    /**
     * @return list<string>
     */
    private function origins(): array
    {
        return array_values(array_filter((array) $this->config->get('cors.origins', [])));
    }
}
