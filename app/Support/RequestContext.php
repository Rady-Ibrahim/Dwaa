<?php

namespace App\Support;

use Illuminate\Support\Str;

final class RequestContext
{
    public static function id(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = request();

        if ($request === null) {
            return null;
        }

        $id = $request->attributes->get('request_id');

        if (is_string($id) && $id !== '') {
            return $id;
        }

        $headerId = trim((string) $request->headers->get('X-Request-Id', ''));

        if ($headerId !== '' && strlen($headerId) <= 128 && preg_match('/^[A-Za-z0-9._-]+$/', $headerId) === 1) {
            $request->attributes->set('request_id', $headerId);

            return $headerId;
        }

        $generated = (string) Str::uuid();
        $request->attributes->set('request_id', $generated);

        return $generated;
    }
}
