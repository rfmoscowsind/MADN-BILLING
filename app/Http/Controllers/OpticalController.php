<?php

namespace App\Http\Controllers;

use App\Domain\Identity\OrganizationAccess as Access;
use App\Domain\Network\OpticalBudget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;

final class OpticalController
{
    public function calculate(Request $request, int $organization): JsonResponse
    {
        Access::requirePermission($request->user(), $organization, 'network.read');
        abort_if(strlen($request->getContent()) > 262144, 413);
        if (! $request->isJson() || $request->query->all() !== []) {
            throw ValidationException::withMessages(['scenario' => 'Kirim satu skenario JSON tanpa parameter query.']);
        }
        try {
            $input = json_decode($request->getContent(), true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($input) || array_is_list($input)) {
                throw new InvalidArgumentException('Skenario harus berupa objek JSON.');
            }
            $result = OpticalBudget::calculate($input);
        } catch (JsonException) {
            throw ValidationException::withMessages(['scenario' => 'Skenario JSON tidak valid.']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['scenario' => $exception->getMessage()]);
        }

        return response()->json(['data' => $result]);
    }
}
