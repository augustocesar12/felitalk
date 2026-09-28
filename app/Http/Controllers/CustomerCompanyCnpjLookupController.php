<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Customers\CustomerCompanyCnpjLookup;
use App\Services\Customers\CustomerCompanyCnpjLookupException;
use App\Support\Cnpj;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerCompanyCnpjLookupController extends Controller
{
    public function __invoke(Request $request, CustomerCompanyCnpjLookup $lookup): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user?->canCreateCustomerCompanies(), 403);

        $cnpj = (string) $request->query('cnpj');
        if (! Cnpj::isValid($cnpj)) {
            return response()->json(['message' => 'Informe um CNPJ válido, incluindo os dígitos verificadores.'], 422);
        }

        try {
            return response()->json(['data' => $lookup->lookup($cnpj)]);
        } catch (CustomerCompanyCnpjLookupException $exception) {
            if ($exception->reason === CustomerCompanyCnpjLookupException::NOT_FOUND) {
                return response()->json(['message' => 'CNPJ não encontrado na base consultada. Confira o número informado.'], 404);
            }

            return response()->json(['message' => 'A consulta de CNPJ está indisponível no momento. Você pode preencher os dados manualmente.'], 503);
        }
    }
}
