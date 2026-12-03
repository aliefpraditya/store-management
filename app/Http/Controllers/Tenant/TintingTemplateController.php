<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\TintingTemplate;
use App\Services\TintingTemplateService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The page that lists the saved tinting mixes with how often each was sold, so the ones nobody uses can be deleted. Mixes are
 * made from the till's tinting window; deleting one never touches a receipt.
 */
class TintingTemplateController extends Controller
{
    public function __construct(private readonly TintingTemplateService $templates) {}

    public function index(): Response
    {
        $tenant = tenant('code');

        return Inertia::render('Tenant/TintingTemplates/Index', [
            'templates' => array_map(
                fn (array $template): array => [...$template, 'delete_url' => route('tenant.tinting-templates.destroy', ['tenant' => $tenant, 'template' => $template['id']])],
                $this->templates->overview(),
            ),
        ]);
    }

    public function destroy(TintingTemplate $template): RedirectResponse
    {
        $this->templates->delete($template);

        return back()->with('success', 'Template dihapus.');
    }
}
