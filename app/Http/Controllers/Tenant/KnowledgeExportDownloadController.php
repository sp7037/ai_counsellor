<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Knowledge\KnowledgeExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class KnowledgeExportDownloadController extends Controller
{
    public function __invoke(Request $request, Tenant $tenant, KnowledgeExportService $exports): StreamedResponse
    {
        Gate::authorize('exportTenantKnowledge', $tenant);

        $format = strtolower((string) $request->query('format', 'csv'));
        $siteId = $request->query('tenant_site_id');
        $siteId = $siteId !== null && $siteId !== '' ? (int) $siteId : null;

        $result = $exports->export($tenant, $format, $siteId, $request->user());

        // Private local disk only — never public web directory.
        abort_unless(Storage::disk($result['disk'])->exists($result['path']), 404);

        return Storage::disk($result['disk'])->download(
            $result['path'],
            $result['filename'],
            ['Content-Type' => $result['mime']],
        );
    }
}
