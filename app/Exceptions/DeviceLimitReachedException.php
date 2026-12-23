<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceLimitReachedException extends Exception
{
    public function __construct(private readonly int $maxDevices, string $message = '')
    {
        parent::__construct(
            $message !== ''
                ? $message
                : 'تم الوصول للحد الأقصى للأجهزة المسجلة. يرجى التواصل مع الإدارة لإدارة أجهزتك.'
        );
    }

    public function render(Request $request): JsonResponse
    {
        $message = $this->getMessage();

        return response()->json([
            'status' => 'error',
            'code' => 'device_limit_reached',
            'message' => $message,
            'max_devices' => $this->maxDevices,
            // Kept temporarily so older clients that read errors.phone keep working.
            'errors' => ['phone' => [$message]],
        ], 409);
    }

    public function report(): void
    {
        // AuthController already logs a throttled warning for this case.
    }
}
