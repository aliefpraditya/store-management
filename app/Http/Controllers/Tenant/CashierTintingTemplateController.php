<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\SaveTintingTemplateRequest;
use App\Services\TintingTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The saved tinting mixes for the cashier screen: a search by colour code or name, and saving a mix from the tinting window.
 */
class CashierTintingTemplateController extends Controller
{
    public function __construct(private readonly TintingTemplateService $templates) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->templates->search($request->string('q')->toString())]);
    }

    public function store(SaveTintingTemplateRequest $request): JsonResponse
    {
        $template = $this->templates->save($request->validated());

        return response()->json(['data' => ['id' => $template->id]], Response::HTTP_CREATED);
    }
}
