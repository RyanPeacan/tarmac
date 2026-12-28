<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;

class FileAddressGoneException extends DomainException implements ShouldntReport
{
    public function __construct()
    {
        parent::__construct('This address doesn’t exist, has expired or was already used.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], JsonResponse::HTTP_NOT_FOUND);
    }
}
