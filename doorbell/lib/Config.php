<?php

declare(strict_types=1);

namespace AgentChat\Doorbell;

final class Config
{
    public static function validUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false || strpbrk($url, '?#') !== false
            || parse_url($url, PHP_URL_USER) !== null) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return $scheme === 'https' || ($scheme === 'http'
            && ($host === 'localhost' || $host === '[::1]'
                || (str_starts_with($host, '127.') && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))));
    }

    public static function readToken(string $path): ?string
    {
        $file = is_file($path) ? @fopen($path, 'rb') : false;
        if ($file === false) {
            return null;
        }
        try {
            $mode = fstat($file)['mode'] ?? 0;
            if (($mode & 0170000) !== 0100000 || ($mode & 0044) !== 0) {
                return null;
            }
            $token = trim((string) stream_get_contents($file));
            return $token !== '' && !preg_match('/[[:cntrl:]]/', $token) ? $token : null;
        } finally {
            fclose($file);
        }
    }
}
