<?php

namespace App\Modules\Subscription\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Modules\Subscription\Support\Blog;
use App\Modules\Subscription\Support\LegalDocuments;
use App\Services\PlatformAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Consola → Documentos legales: términos, privacidad, cookies y nivel de servicio. Versiones (lo
 * publicado no cambia), revisión legal y quién aceptó cada versión al registrarse.
 */
class LegalDocumentsController extends Controller
{
    public function index(string $page): JsonResponse
    {
        return response()->json(LegalDocuments::list($page));
    }

    public function show(string $document): JsonResponse
    {
        return response()->json(LegalDocuments::show($document));
    }

    public function store(string $page, Request $request): JsonResponse
    {
        [$doc, $created] = LegalDocuments::newVersion($page, $request->user()->id);
        if ($created) {
            $this->audit($request, 'platform.legal.draft_create', $doc['id'], null, ['documento' => $doc['name'], 'version' => $doc['version']]);
        }

        return response()->json($doc, $created ? 201 : 200);
    }

    public function update(string $document, Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'body_html' => ['nullable', 'string', 'max:300000'],
            'change_summary' => ['nullable', 'string', 'max:300'],
            'lock_version' => ['nullable', 'integer'],
        ]);
        $doc = LegalDocuments::update($document, $data, $request->user()->id);
        $this->audit($request, 'platform.legal.draft_update', $doc['id'], null, ['documento' => $doc['name'], 'version' => $doc['version']]);

        return response()->json($doc);
    }

    public function publish(string $document, Request $request): JsonResponse
    {
        $data = $request->validate(['legal_reviewed' => ['nullable', 'boolean']]);
        $user = $request->user();
        [$doc, $replaces] = LegalDocuments::publish($document, (bool) ($data['legal_reviewed'] ?? false), $user->id, (string) $user->name);
        $this->audit($request, 'platform.legal.publish', $doc['id'], $replaces ? ['version' => $replaces] : null, [
            'documento' => $doc['name'], 'version' => $doc['version'], 'revisada' => $doc['legal_reviewed'], 'cambios' => $doc['change_summary'],
        ]);

        return response()->json($doc);
    }

    public function reviewed(string $document, Request $request): JsonResponse
    {
        $user = $request->user();
        $doc = LegalDocuments::markReviewed($document, $user->id, (string) $user->name);
        $this->audit($request, 'platform.legal.reviewed', $doc['id'], null, ['documento' => $doc['name'], 'version' => $doc['version']]);

        return response()->json($doc);
    }

    public function destroy(string $document, Request $request): JsonResponse
    {
        $deleted = LegalDocuments::deleteDraft($document);
        $this->audit($request, 'platform.legal.draft_delete', $document, ['documento' => LegalDocuments::NAMES[$deleted['kind']], 'version' => $deleted['version']], null);

        return response()->json(['deleted' => true]);
    }

    public function acceptances(string $page, Request $request): JsonResponse
    {
        return response()->json(LegalDocuments::acceptances($page, $request->only(['q', 'version', 'page', 'per_page'])));
    }

    private function audit(Request $request, string $action, ?string $id, ?array $before, ?array $after): void
    {
        PlatformAuditLogger::log($request->user()->id, $action, 'LegalDocument', $id, $before, $after, [], Blog::CONNECTION);
    }
}
