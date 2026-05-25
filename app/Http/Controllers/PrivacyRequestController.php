<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Organization;
use App\Models\PrivacyRequest;
use App\Services\Privacy\ContactAnonymizationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PrivacyRequestController extends Controller
{
    public function __construct(
        private readonly ContactAnonymizationService $contactAnonymizationService,
    ) {
    }

    public function index(Request $request): View
    {
        $organization = $this->resolveAuthorizedOrganization($request);

        return view('settings.privacy-requests.index', [
            'requests' => PrivacyRequest::query()
                ->with(['contact', 'resolvedBy'])
                ->where('organization_id', $organization->id)
                ->latest('id')
                ->get(),
            'contacts' => Contact::query()
                ->where('organization_id', $organization->id)
                ->orderBy('name')
                ->get(),
            'typeOptions' => PrivacyRequest::typeOptions(),
            'statusOptions' => PrivacyRequest::statusOptions(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);

        $validated = $request->validate([
            'contact_id' => ['nullable', Rule::exists('contacts', 'id')->where('organization_id', $organization->id)],
            'requester_name' => ['required', 'string', 'max:255'],
            'requester_email' => ['nullable', 'email', 'max:255'],
            'requester_phone' => ['nullable', 'string', 'max:50'],
            'request_type' => ['required', Rule::in(array_keys(PrivacyRequest::typeOptions()))],
            'notes' => ['required', 'string', 'max:4000'],
        ]);

        PrivacyRequest::query()->create([
            'organization_id' => $organization->id,
            'contact_id' => $validated['contact_id'] ?? null,
            'requester_name' => $validated['requester_name'],
            'requester_email' => $validated['requester_email'] ?? null,
            'requester_phone' => $validated['requester_phone'] ?? null,
            'request_type' => $validated['request_type'],
            'status' => PrivacyRequest::STATUS_OPEN,
            'notes' => $validated['notes'],
        ]);

        return redirect()
            ->route('settings.privacy-requests.index')
            ->with('success', 'Solicitação LGPD registrada com sucesso.');
    }

    public function update(Request $request, PrivacyRequest $privacyRequest): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($privacyRequest->organization_id === $organization->id, 403);

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(PrivacyRequest::statusOptions()))],
            'resolution_notes' => ['nullable', 'string', 'max:4000'],
            'apply_contact_anonymization' => ['nullable', 'boolean'],
        ]);

        if (
            $request->boolean('apply_contact_anonymization')
            && $privacyRequest->contact
            && $validated['status'] === PrivacyRequest::STATUS_RESOLVED
        ) {
            $this->contactAnonymizationService->anonymize(
                $privacyRequest->contact,
                $request->user(),
                'Solicitação LGPD #' . $privacyRequest->id
            );
        }

        $privacyRequest->forceFill([
            'status' => $validated['status'],
            'resolution_notes' => $validated['resolution_notes'] ?? null,
            'resolved_by' => $request->user()?->id,
            'resolved_at' => in_array($validated['status'], [PrivacyRequest::STATUS_RESOLVED, PrivacyRequest::STATUS_REJECTED], true)
                ? now()
                : null,
        ])->save();

        return redirect()
            ->route('settings.privacy-requests.index')
            ->with('success', 'Solicitação LGPD atualizada com sucesso.');
    }

    private function resolveAuthorizedOrganization(Request $request): Organization
    {
        $user = $request->user();
        abort_unless($user && ($user->isAdmin() || $user->isManager()), 403);

        return Organization::query()->findOrFail($user->organization_id);
    }
}
