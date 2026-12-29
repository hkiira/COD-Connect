<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CashDrawerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return $this->notImplemented();
    }

    public function create(Request $request): JsonResponse
    {
        return $this->notImplemented();
    }

    public function store(Request $request): JsonResponse
    {
        return $this->notImplemented();
    }

    public function show($id): JsonResponse
    {
        return $this->notImplemented();
    }

    public function edit(Request $request, $id): JsonResponse
    {
        return $this->notImplemented();
    }

    public function update(Request $request, $id): JsonResponse
    {
        return $this->notImplemented();
    }

    public function destroy($id): JsonResponse
    {
        return $this->notImplemented();
    }

    private function notImplemented(): JsonResponse
    {
        return response()->json([
            'statut' => 0,
            'message' => 'Cash drawer endpoint is not implemented yet.',
        ], 501);
    }
}
