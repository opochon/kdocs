<?php

declare(strict_types=1);

namespace Ged\Ingestion\Ocr;

/** Transport HTTP par défaut (curl), délai borné et code rendu sans exception. */
final class CurlTransport implements Transport
{
    public function appeler(string $methode, string $url, array $entetes, string $corps, int $delai): array
    {
        if (!function_exists('curl_init')) {
            return ['code' => 0, 'corps' => '', 'expire' => false];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['code' => 0, 'corps' => '', 'expire' => false];
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => max(1, $delai),
            CURLOPT_HTTPHEADER => $entetes,
            CURLOPT_CUSTOMREQUEST => $methode,
        ];
        if ($corps !== '') {
            $options[CURLOPT_POSTFIELDS] = $corps;
        }
        curl_setopt_array($ch, $options);
        $brut = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $expire = $brut === false && curl_errno($ch) === CURLE_OPERATION_TIMEDOUT;
        curl_close($ch);

        return ['code' => $code, 'corps' => is_string($brut) ? $brut : '', 'expire' => $expire];
    }
}
