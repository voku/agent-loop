<?php

declare(strict_types=1);

namespace voku\AgentLoop\ExternalIssue;

use CurlHandle;

final readonly class CurlTrackerHttp implements TrackerHttp
{
    private const int MAX_REDIRECTS = 3;

    private const int TIMEOUT_SECONDS = 60;

    public function read(string $url, array $allowedPrefixes, int $maxBytes, ?string $authorization = null, ?string $jsonBody = null): string
    {
        if (!extension_loaded('curl')) {
            throw new TrackerRequestFailed('Reading from a tracker needs the PHP extension curl.');
        }

        $origin = $this->origin($url);
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; ++$hop) {
            if (!$this->isAllowed($url, $allowedPrefixes)) {
                throw new TrackerRequestFailed('Refused to read ' . $this->withoutQuery($url) . ': not an approved tracker address.');
            }
            [$status, $body, $location] = $this->request($url, $maxBytes, $this->origin($url) === $origin ? $authorization : null, $jsonBody);
            if ($status >= 300 && $status < 400 && $location !== '' && $jsonBody === null) {
                $url = $location;

                continue;
            }
            if ($status !== 200) {
                throw new TrackerRequestFailed(sprintf('HTTP %d for %s', $status, $this->withoutQuery($url)), $status);
            }

            return $body;
        }

        throw new TrackerRequestFailed('Too many redirects for ' . $this->withoutQuery($url));
    }

    /** @return array{int, string, string} status, body and the absolute redirect target */
    private function request(string $url, int $maxBytes, ?string $authorization, ?string $jsonBody): array
    {
        $headers = ['User-Agent: agent-loop'];
        if ($authorization !== null) {
            $headers[] = 'Authorization: ' . $authorization;
        }
        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        $body = '';
        $tooLarge = false;
        $handle = curl_init($url);
        if ($handle === false) {
            throw new TrackerRequestFailed('Could not start a request for ' . $this->withoutQuery($url));
        }
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;

                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ] + ($jsonBody === null ? [] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $jsonBody]));
        $completed = curl_exec($handle);
        if ($tooLarge) {
            throw new TrackerRequestFailed(sprintf('%s is larger than the limit of %d bytes.', $this->withoutQuery($url), $maxBytes));
        }
        if ($completed === false) {
            throw new TrackerRequestFailed('Could not read ' . $this->withoutQuery($url) . ': ' . curl_strerror(curl_errno($handle)));
        }

        return [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body, (string) curl_getinfo($handle, CURLINFO_REDIRECT_URL)];
    }

    /** @param non-empty-list<string> $allowedPrefixes */
    private function isAllowed(string $url, array $allowedPrefixes): bool
    {
        // User info and dot segments could make a URL with an approved prefix mean another address.
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (parse_url($url, PHP_URL_USER) !== null || preg_match('#(?:^|/)(?:\.|%2e){1,2}(?:/|$)#i', $path) === 1) {
            return false;
        }
        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($url, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return is_array($parts) ? sprintf('%s://%s:%s', $parts['scheme'] ?? '', $parts['host'] ?? '', $parts['port'] ?? '') : '';
    }

    private function withoutQuery(string $url): string
    {
        // User info can hold a password as well.
        return preg_replace('#//[^/?\#]*@#', '//', explode('?', $url, 2)[0]) ?? '';
    }
}
