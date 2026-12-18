<?php

namespace App\Services\Generation;

use App\Exceptions\ContentFiltered;
use App\Exceptions\ProviderUnavailable;
use App\Services\Admin\ProviderJournal;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

class MusicFailure extends RuntimeException
{
    public const REPORTED = 'Произошла неожиданная ошибка. Мы сообщили разработчикам.';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    // Inspect diagnostics only. A task may echo the user's title, prompt or lyrics.
    private static function diagnostics(array $body, int $depth = 0): string
    {
        $parts = [];
        foreach ($body as $key => $value) {
            $field = strtolower(str_replace('_', '', (string) $key));
            if ($field === 'resultjson' && is_string($value)) {
                $value = json_decode($value, true);
            }
            if (is_array($value) && $depth < 6 && (is_int($key) || in_array($field, [
                'data', 'resultjson', 'resultobject', 'result', 'response', 'error', 'errors', 'detail', 'details', 'cause',
            ], true))) {
                $parts[] = self::diagnostics($value, $depth + 1);
            } elseif (is_string($value) && in_array($field, [
                'msg', 'message', 'messageen', 'messageru', 'detail', 'reason', 'error', 'errorcode',
                'errormsg', 'errormessage', 'failcode', 'failmsg', 'failmessage', 'failreason', 'errortype', 'errorreason', 'code', 'type', 'status',
            ], true)) {
                $parts[] = $value;
            }
        }

        return implode(' ', $parts);
    }

    public static function kieCopyright(Response $response, string $stage): bool
    {
        if ($stage === 'download' && $response->successful()) {
            return false;
        }
        $body = $response->json();
        if (! is_array($body)) {
            return $response->failed() && ProviderJournal::isCopyright(substr($response->body(), 0, 4096));
        }
        $message = self::diagnostics($body);
        if (ProviderJournal::isCopyright($message)) {
            return true;
        }

        // Suno task code 413 denotes a match. HTTP/upload 413 is a transport limit.
        if (! in_array($stage, ['submit', 'poll'], true) || preg_match('/too large|too big|payload size|file size|exceeds?.{0,20}(?:MB|bytes)|слишком больш/iu', $message)) {
            return false;
        }
        $data = $body['data'] ?? [];
        if ($response->status() === 413 && preg_match('/content[ _-]+conflict/i', $message)) {
            return true;
        }

        return (int) ($data['failCode'] ?? 0) === 413 || (int) ($data['errorCode'] ?? 0) === 413
            || ($response->status() !== 413 && (int) ($body['code'] ?? 0) === 413);
    }

    public static function reason(Throwable $error): string
    {
        if ($error instanceof self) {
            return $error->reason;
        }
        if ($error instanceof ContentFiltered) {
            return 'content_filtered';
        }
        if ($error instanceof ConnectionException) {
            return preg_match('/timed?\s*out|timeout/i', $error->getMessage()) ? 'timeout' : 'connection';
        }
        if ($error instanceof RequestException) {
            $response = $error->response;
            if (self::kieCopyright($response, 'download')) {
                return 'copyright';
            }
            $message = $response->json('error.message') ?? $response->json('detail.message_en')
                ?? $response->json('detail.message_ru') ?? $response->json('message') ?? $response->json('detail') ?? '';
            $code = $response->json('error.code') ?? $response->json('error.type') ?? $response->json('detail.error') ?? '';

            return self::providerReason($response->status(), (is_string($message) ? $message : '').' '.(is_string($code) ? $code : ''));
        }
        $reason = self::providerReason(null, $error->getMessage());

        return $reason === 'failed' && $error instanceof ProviderUnavailable ? 'unavailable' : $reason;
    }

    public static function providerReason(?int $code, string $message): string
    {
        return match (true) {
            ProviderJournal::isCopyright($message) => 'copyright',
            $code === 402, (bool) preg_match('/insufficient[ _-]*(?:credits?|tokens?|funds?|balance|(?:user[ _-]*)?quota)|no credits|not enough (?:credits|tokens)|credit_balance_exhausted|out of credits|billing.hard.limit|spend_limit_exceeded|pre_consume_token_quota_failed|недостаточно (?:средств|токенов|кредитов)|не хватает (?:средств|токенов|кредитов)/iu', $message) => 'credits',
            (bool) preg_match('/content[ _-]*policy|safety|moderat|sensitive|nsfw|prohibited|flagged|artist name/i', $message) => 'content_filtered',
            (bool) preg_match('/verif(?:y|ication).*(?:phrase|audio)|(?:phrase|voice|speaker).*(?:match|mismatch)|no (?:human )?(?:voice|vocals?) detected/i', $message) => 'voice_verification',
            (bool) preg_match('/(?:audio|recording|vocal|file).{0,40}(?:too (?:short|long)|duration|seconds|minutes)|(?:duration|length).{0,30}(?:audio|vocal|recording)/i', $message) => 'audio_duration',
            (bool) preg_match('/(?:audio|recording|codec|media|file).{0,32}(?:unsupported|not supported|invalid format)|(?:unsupported|invalid|cannot decode).{0,24}(?:audio|codec|file format)/i', $message), $code === 415 => 'audio_format',
            $code === 413, (bool) preg_match('/too large|file size/i', $message) => 'size',
            $code === 429, (bool) preg_match('/rate.limit|too many requests|concurren/i', $message) => 'rate_limit',
            $code === 408 || $code === 504, (bool) preg_match('/time.?out|timed out|no result in time/i', $message) => 'timeout',
            in_array($code, [401, 403, 451, 455, 503, 505], true), (bool) preg_match('/API_KEY is not set|maintenance|service unavailable|model.{0,25}not (?:found|available)/i', $message) => 'unavailable',
            $code === 404 => 'not_found',
            $code === 409 => 'conflict',
            in_array($code, [400, 422], true), (bool) preg_match('/invalid (?:input|parameter)|missing source audio|missing music references|required field/i', $message) => 'input',
            (bool) preg_match('/returned no |invalid audio file|empty answer|no image|result is empty|no download url/i', $message) => 'result',
            $code !== null && $code >= 500 && $code !== 501 => 'upstream',
            default => 'failed',
        };
    }
}
