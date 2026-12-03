<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ScopesByAuthUser;
use App\Models\Attraction;
use App\Models\AttractionPurchase;
use App\Models\Booking;
use App\Models\Customer;
use App\Models\EmailNotification;
use App\Models\Package;
use App\Models\Promo;
use App\Models\VisitFollowUp;
use App\Services\EmailNotificationService;
use App\Services\VisitFollowUpService;
use App\Support\EmailHtml;
use App\Support\TemplatePlaceholders;
use Database\Seeders\DefaultEmailNotificationSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class EmailNotificationController extends Controller
{
    use ScopesByAuthUser;

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();

        if ($user->company_id) {
            $company = \App\Models\Company::find($user->company_id);
            if ($company) {
                DefaultEmailNotificationSeeder::seedForCompany($company);
            }
        }

        $query = EmailNotification::with(array_merge(['company', 'location', 'template'], EmailNotification::supportsPromo() ? ['promo.creator'] : []))
            ->where('company_id', $user->company_id);

        if (in_array($user->role, ['location_manager', 'attendant'], true) && $user->location_id) {
            $query->where(function ($q) use ($user) {
                $q->where('location_id', $user->location_id)
                  ->orWhereNull('location_id');
            });
        }

        if ($request->has('location_id')) {
            $query->where(function ($q) use ($request) {
                $q->where('location_id', $request->location_id)
                    ->orWhereNull('location_id');
            });
        }

        if ($request->has('trigger_type')) {
            $query->where('trigger_type', $request->trigger_type);
        }

        if ($request->has('entity_type')) {
            $query->where('entity_type', $request->entity_type);
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->has('is_default')) {
            $query->where('is_default', $request->boolean('is_default'));
        }

        if ($request->filled('search')) {
            $terms = preg_split('/\s+/', trim((string) $request->search), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($terms as $term) {
                $like = '%' . $term . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('name', 'like', $like)
                      ->orWhere('subject', 'like', $like)
                      ->orWhere('description', 'like', $like)
                      ->orWhere('trigger_type', 'like', $like);
                });
            }
        }

        $query->withCount('logs');

        $sortBy = $request->get('sort_by');
        $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
        if (!in_array($sortOrder, ['asc', 'desc'], true)) {
            $sortOrder = 'desc';
        }

        if (in_array($sortBy, ['name', 'subject', 'is_active', 'created_at', 'updated_at'], true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('is_default', 'desc')
                ->orderBy('created_at', 'desc');
        }

        $notifications = $query->paginate($request->per_page ?? 15);

        $notifications->getCollection()->transform(function ($notification) use ($user) {
            $notification->effective_subject = $notification->getEffectiveSubject();
            $notification->effective_body = $notification->getEffectiveBody();
            $notification->is_subject_customized = $notification->is_default
                ? $notification->isSubjectCustomized()
                : false;
            $notification->is_body_customized = $notification->is_default
                ? $notification->isBodyCustomized()
                : false;
            $notification->promo_summary = $this->promoSummary($notification);
            $notification->can_edit = $this->visitWriteRefusal($notification, $user) === null;
            return $notification;
        });

        return response()->json([
            'success' => true,
            'data' => $notifications,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $allTriggerTypes = array_keys(EmailNotification::getAllTriggerTypes());
        $allEntityTypes = array_keys(EmailNotification::getEntityTypes());
        $allRecipientTypes = array_keys(EmailNotification::getRecipientTypes());

        $this->scrubExcludedEmails($request);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'trigger_type' => ['required', Rule::in($allTriggerTypes)],
            'entity_type' => ['required', Rule::in($allEntityTypes)],
            'entity_ids' => 'nullable|array',
            'entity_ids.*' => 'integer',
            'email_template_id' => ['nullable', Rule::exists('email_templates', 'id')->where('company_id', Auth::user()?->company_id)->where(fn ($query) => $query->whereNull('category')->orWhere('category', '!=', \App\Models\EmailTemplate::CATEGORY_EVENT_PHOTOS))],
            'subject' => 'required_without:email_template_id|nullable|string|max:255',
            'body' => ['required_without:email_template_id', 'nullable', 'string', EmailHtml::rule()],
            'recipient_types' => 'required|array|min:1',
            'recipient_types.*' => [Rule::in($allRecipientTypes)],
            'custom_emails' => 'nullable|array',
            'custom_emails.*' => 'email',
            'excluded_emails' => 'nullable|array',
            'excluded_emails.*' => 'email',
            'include_qr_code' => 'boolean',
            'is_active' => 'boolean',
            'location_id' => 'nullable|exists:locations,id',
            'send_before_hours' => 'nullable|integer|min:1',
            'send_after_hours' => 'nullable|integer|min:1',
            'promo_id' => 'nullable|integer',
            'from_name' => 'nullable|string|max:120',
            'review_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'activity_filter' => ['nullable', Rule::in(EmailNotification::ACTIVITY_FILTERS)],
        ]);

        $user = Auth::user();

        if (!empty($validated['location_id']) && !\App\Models\Location::whereKey($validated['location_id'])->where('company_id', $user->company_id)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Choose one of your company\'s locations.',
                'errors' => ['location_id' => ['Choose one of your company\'s locations.']],
            ], 422);
        }

        if ($refused = $this->visitWriteRefusal(null, $user, $validated)) {
            return $refused;
        }

        if ($refused = $this->locationWriteRefusal($user, $validated)) {
            return $refused;
        }

        if ($refused = $this->applyVisitRules($validated, null, $user)) {
            return $refused;
        }

        try {
            DB::beginTransaction();

            $notification = EmailNotification::create([
                'company_id' => $user->company_id,
                'location_id' => in_array($user->role, ['company_admin', 'admin'], true) && array_key_exists('location_id', $validated)
                    ? $validated['location_id']
                    : ($validated['location_id'] ?? $user->location_id),
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'trigger_type' => $validated['trigger_type'],
                'entity_type' => $validated['entity_type'],
                'entity_ids' => $validated['entity_ids'] ?? [],
                'email_template_id' => $validated['email_template_id'] ?? null,
                'subject' => $validated['subject'] ?? null,
                'body' => $validated['body'] ?? null,
                'recipient_types' => $validated['recipient_types'],
                'custom_emails' => $validated['custom_emails'] ?? [],
                'include_qr_code' => $validated['include_qr_code'] ?? true,
                'is_active' => $validated['is_active'] ?? true,
                'is_default' => false,
                'send_before_hours' => $validated['send_before_hours'] ?? null,
                'send_after_hours' => $validated['send_after_hours'] ?? null,
            ] + (EmailNotification::supportsPromo() ? ['promo_id' => $validated['promo_id'] ?? null] : [])
              + (EmailNotification::supportsFollowUpSettings() ? [
                  'from_name' => $validated['from_name'] ?? null,
                  'review_url' => $validated['review_url'] ?? null,
                  'activity_filter' => $validated['activity_filter'] ?? null,
              ] : [])
              + (EmailNotification::supportsExcludedEmails() ? [
                  'excluded_emails' => EmailNotification::normalizeEmails($validated['excluded_emails'] ?? []),
              ] : []));

            DB::commit();

            $notification->load(['company', 'location', 'template']);

            return response()->json([
                'success' => true,
                'message' => 'Email notification created successfully',
                'data' => $notification,
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to create email notification: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to create email notification',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function show(EmailNotification $emailNotification): JsonResponse
    {
        $user = Auth::user();

        if ($emailNotification->company_id !== $user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        if ($denied = $this->denyForeignRecord($emailNotification, 'email notification')) {
            return $denied;
        }

        $emailNotification->load(array_merge(['company', 'location', 'template', 'logs' => function ($query) {
            $query->orderBy('created_at', 'desc')->limit(50);
        }], EmailNotification::supportsPromo() ? ['promo.creator'] : []));

        $stats = [
            'total_sent' => $emailNotification->logs()->sent()->count(),
            'total_failed' => $emailNotification->logs()->failed()->count(),
            'total_pending' => $emailNotification->logs()->pending()->count(),
        ];

        $entityNames = $this->getEntityNames($emailNotification);

        $defaultInfo = null;
        if ($emailNotification->is_default) {
            $defaultInfo = [
                'default_key' => $emailNotification->default_key,
                'is_body_customized' => $emailNotification->isBodyCustomized(),
                'is_subject_customized' => $emailNotification->isSubjectCustomized(),
                'default_subject' => $emailNotification->default_subject,
                'default_body' => $emailNotification->default_body,
            ];
        }

        $emailNotification->effective_subject = $emailNotification->getEffectiveSubject();
        $emailNotification->effective_body = $emailNotification->getEffectiveBody();
        $emailNotification->promo_summary = $this->promoSummary($emailNotification);
        $emailNotification->can_edit = $this->visitWriteRefusal($emailNotification, $user) === null;
        $emailNotification->visit_overrides = $emailNotification->isVisitTrigger()
            ? app(VisitFollowUpService::class)->overridesFor($emailNotification)
            : [];

        return response()->json([
            'success' => true,
            'data' => $emailNotification,
            'statistics' => $stats,
            'entity_names' => $entityNames,
            'default_info' => $defaultInfo,
        ]);
    }

    public function update(Request $request, EmailNotification $emailNotification): JsonResponse
    {
        $user = Auth::user();

        if ($emailNotification->company_id !== $user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        if ($denied = $this->denyForeignRecord($emailNotification, 'email notification')) {
            return $denied;
        }

        if ($refused = $this->companyWideWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        if ($refused = $this->salesReportWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        $allTriggerTypes = array_keys(EmailNotification::getAllTriggerTypes());
        $allEntityTypes = array_keys(EmailNotification::getEntityTypes());
        $allRecipientTypes = array_keys(EmailNotification::getRecipientTypes());

        $this->scrubExcludedEmails($request);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'trigger_type' => ['sometimes', 'required', Rule::in($allTriggerTypes)],
            'entity_type' => ['sometimes', 'required', Rule::in($allEntityTypes)],
            'entity_ids' => 'nullable|array',
            'entity_ids.*' => 'integer',
            'email_template_id' => ['nullable', Rule::exists('email_templates', 'id')->where('company_id', Auth::user()?->company_id)->where(fn ($query) => $query->whereNull('category')->orWhere('category', '!=', \App\Models\EmailTemplate::CATEGORY_EVENT_PHOTOS))],
            'subject' => 'nullable|string|max:255',
            'body' => ['nullable', 'string', EmailHtml::rule()],
            'recipient_types' => 'sometimes|required|array|min:1',
            'recipient_types.*' => [Rule::in($allRecipientTypes)],
            'custom_emails' => 'nullable|array',
            'custom_emails.*' => 'email',
            'excluded_emails' => 'nullable|array',
            'excluded_emails.*' => 'email',
            'include_qr_code' => 'boolean',
            'is_active' => 'boolean',
            'location_id' => 'nullable|exists:locations,id',
            'send_before_hours' => 'nullable|integer|min:1',
            'send_after_hours' => 'nullable|integer|min:1',
            'description' => 'nullable|string|max:1000',
            'promo_id' => 'nullable|integer',
            'from_name' => 'nullable|string|max:120',
            'review_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
            'activity_filter' => ['nullable', Rule::in(EmailNotification::ACTIVITY_FILTERS)],
        ]);

        if ($emailNotification->is_default) {
            $allowedDefaultFields = ['subject', 'body', 'is_active', 'include_qr_code', 'recipient_types', 'custom_emails', 'excluded_emails', 'send_before_hours', 'send_after_hours', 'description', 'promo_id', 'from_name', 'review_url'];
            $validated = array_intersect_key($validated, array_flip($allowedDefaultFields));
        }

        if (!empty($validated['location_id']) && !\App\Models\Location::whereKey($validated['location_id'])->where('company_id', $user->company_id)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Choose one of your company\'s locations.',
                'errors' => ['location_id' => ['Choose one of your company\'s locations.']],
            ], 422);
        }

        if ($refused = $this->visitWriteRefusal($emailNotification, $user, $validated)) {
            return $refused;
        }

        if (array_key_exists('location_id', $validated) && ($refused = $this->locationWriteRefusal($user, $validated))) {
            return $refused;
        }

        if ($refused = $this->applyVisitRules($validated, $emailNotification, $user)) {
            return $refused;
        }

        if (!EmailNotification::supportsPromo()) {
            unset($validated['promo_id']);
        }

        if (!EmailNotification::supportsFollowUpSettings()) {
            unset($validated['from_name'], $validated['review_url'], $validated['activity_filter']);
        }

        if (!EmailNotification::supportsExcludedEmails()) {
            unset($validated['excluded_emails']);
        } elseif (array_key_exists('excluded_emails', $validated)) {
            $validated['excluded_emails'] = EmailNotification::normalizeEmails($validated['excluded_emails']);
        }

        try {
            $emailNotification->update($validated);

            $emailNotification->load(['company', 'location', 'template']);

            return response()->json([
                'success' => true,
                'message' => 'Email notification updated successfully',
                'data' => $emailNotification,
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to update email notification: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to update email notification',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function destroy(EmailNotification $emailNotification): JsonResponse
    {
        $user = Auth::user();

        if ($emailNotification->company_id !== $user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        if ($denied = $this->denyForeignRecord($emailNotification, 'email notification')) {
            return $denied;
        }

        if ($refused = $this->companyWideWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        if ($refused = $this->salesReportWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        if ($emailNotification->is_default) {
            return response()->json([
                'success' => false,
                'message' => 'Default email notifications cannot be deleted. You can disable them or reset to default instead.',
            ], 403);
        }

        if ($refused = $this->visitWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        $emailNotification->delete();

        return response()->json([
            'success' => true,
            'message' => 'Email notification deleted successfully',
        ]);
    }

    public function toggleStatus(EmailNotification $emailNotification): JsonResponse
    {
        $user = Auth::user();

        if ($emailNotification->company_id !== $user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        if ($denied = $this->denyForeignRecord($emailNotification, 'email notification')) {
            return $denied;
        }

        if ($refused = $this->companyWideWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        if ($refused = $this->salesReportWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        if ($refused = $this->visitWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        $emailNotification->update([
            'is_active' => !$emailNotification->is_active,
        ]);

        $emailNotification->load(['company', 'location', 'template']);
        $emailNotification->promo_summary = $this->promoSummary($emailNotification);
        $emailNotification->can_edit = true;

        return response()->json([
            'success' => true,
            'message' => 'Email notification status updated',
            'data' => $emailNotification,
        ]);
    }

    public function duplicate(EmailNotification $emailNotification): JsonResponse
    {
        $user = Auth::user();

        if ($emailNotification->company_id !== $user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        if ($denied = $this->denyForeignRecord($emailNotification, 'email notification')) {
            return $denied;
        }

        if ($emailNotification->is_default && !$emailNotification->isVisitTrigger()) {
            return response()->json([
                'success' => false,
                'message' => 'Built-in emails cannot be duplicated. Edit this one directly instead.',
            ], 422);
        }

        $newNotification = $emailNotification->replicate();

        if ($emailNotification->isVisitTrigger() && !in_array((string) $user->role, ['company_admin', 'admin'], true)) {
            if ($user->role !== 'location_manager' || !$user->location_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only a manager or company admin can set up follow-up emails.',
                ], 403);
            }

            $newNotification->location_id = $user->location_id;
        }

        if (!$this->isCompanyLevel($user)) {
            $newNotification->location_id = $this->staffLocationIds(request())[0] ?? $user->location_id;
        }

        $newNotification->name = $emailNotification->name . ' (Copy)';
        $newNotification->is_active = false;

        if ($emailNotification->is_default) {
            $newNotification->subject = $emailNotification->getEffectiveSubject();
            $newNotification->body = $emailNotification->getEffectiveBody();
            $newNotification->is_default = false;
            $newNotification->default_key = null;
            $newNotification->default_subject = null;
            $newNotification->default_body = null;
        }

        $newNotification->save();

        $newNotification->load(['company', 'location', 'template']);

        return response()->json([
            'success' => true,
            'message' => 'Email notification duplicated successfully',
            'data' => $newNotification,
        ]);
    }

    public function getEntities(Request $request): JsonResponse
    {
        $user = Auth::user();
        $entityType = $request->input('entity_type', 'package');
        $locationId = $request->input('location_id');
        $homeLocationId = in_array($user->role, ['company_admin', 'admin'], true) ? null : $user->location_id;
        $inCompany = fn ($query) => $query->whereHas('location', fn ($location) => $location->where('company_id', $user->company_id));

        if ($entityType === 'package') {
            $query = Package::query()->tap($inCompany);

            if ($locationId) {
                $query->where('location_id', $locationId);
            } elseif ($homeLocationId) {
                $query->where('location_id', $homeLocationId);
            }

            $columns = ['id', 'name', 'location_id', 'is_active'];
            if (Package::supportsEscapeRoomFlag()) {
                $columns[] = 'is_escape_room';
            }

            $entities = $query->select($columns)
                ->where('is_active', true)
                ->orderBy('name')
                ->get();
        } elseif ($entityType === 'event') {
            $query = \App\Models\Event::query()->tap($inCompany);

            if ($locationId) {
                $query->where('location_id', $locationId);
            } elseif ($homeLocationId) {
                $query->where('location_id', $homeLocationId);
            }

            $entities = $query->select('id', 'name', 'location_id', 'is_active')
                ->where('is_active', true)
                ->orderBy('name')
                ->get();
        } else {
            $query = Attraction::query()->tap($inCompany);

            if ($locationId) {
                $query->where('location_id', $locationId);
            } elseif ($homeLocationId) {
                $query->where('location_id', $homeLocationId);
            }

            $entities = $query->select('id', 'name', 'location_id', 'is_active')
                ->where('is_active', true)
                ->orderBy('name')
                ->get();
        }

        $locationNames = \App\Models\Location::whereIn('id', $entities->pluck('location_id')->filter()->unique())->pluck('name', 'id');
        $entities->each(fn ($entity) => $entity->setAttribute('location_name', $locationNames[$entity->location_id] ?? null));

        return response()->json([
            'success' => true,
            'data' => $entities,
        ]);
    }

    public function getVariables(Request $request): JsonResponse
    {
        $triggerType = $request->input('trigger_type', 'booking_created');
        $triggerType = is_string($triggerType) ? $triggerType : 'booking_created';

        $variables = EmailNotificationService::getAvailableVariables();

        $category = EmailNotification::getTriggerCategory($triggerType)
            ?? ($triggerType === EmailNotification::TRIGGER_PURCHASE_RESCHEDULED ? 'purchase' : null);

        $type = match ($category) {
            'visit' => $triggerType === EmailNotification::TRIGGER_VISIT_FOLLOWUP ? 'visit_followup' : 'visit_completed',
            'booking', 'payment', 'purchase', 'event', 'waiver', 'concern', 'report' => $category,
            default => null,
        };

        $common = $variables['common'] ?? [];

        if ($type === 'report') {
            $common = [
                'Company' => ['company_name' => $common['Company']['company_name'] ?? 'Company name'],
                'Date/Time' => [
                    'current_date' => $common['Date/Time']['current_date'] ?? 'Current date (formatted)',
                    'current_year' => $common['Date/Time']['current_year'] ?? 'Current year',
                ],
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'specific' => $type ? ($variables[$type] ?? []) : [],
                'common' => $common,
            ],
        ]);
    }

    public function getTriggerTypes(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => EmailNotification::getTriggerTypes(),
            'flat' => EmailNotification::getAllTriggerTypes(),
        ]);
    }

    public function getEntityTypes(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => EmailNotification::getEntityTypes(),
        ]);
    }

    public function getRecipientTypes(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => EmailNotification::getRecipientTypes(),
        ]);
    }

    public function getLogs(Request $request, EmailNotification $emailNotification): JsonResponse
    {
        $user = Auth::user();

        if ($emailNotification->company_id !== $user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        if ($denied = $this->denyForeignRecord($emailNotification, 'email notification')) {
            return $denied;
        }

        $query = $emailNotification->logs();

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $logs = $query->orderBy('created_at', 'desc')
            ->paginate($request->per_page ?? 20);

        return response()->json([
            'success' => true,
            'data' => $logs,
        ]);
    }

    public function resendLog(Request $request, EmailNotification $emailNotification, int $logId): JsonResponse
    {
        $user = Auth::user();

        if ($emailNotification->company_id !== $user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        if ($denied = $this->denyForeignRecord($emailNotification, 'email notification')) {
            return $denied;
        }

        $log = $emailNotification->logs()->findOrFail($logId);

        if ($log->status !== 'failed') {
            return response()->json([
                'success' => false,
                'message' => 'Can only resend failed notifications',
            ], 400);
        }

        try {
            $service = new EmailNotificationService();

            $entity = $log->notifiable;

            if (!$entity) {
                return response()->json([
                    'success' => false,
                    'message' => 'Original booking/purchase not found',
                ], 404);
            }

            if ($emailNotification->isVisitTrigger()) {
                return $this->resendVisitLog($emailNotification, $log, $entity, $user);
            }

            if (!$entity instanceof Booking && !$entity instanceof AttractionPurchase) {
                return response()->json([
                    'success' => false,
                    'message' => 'This kind of email cannot be resent from here.',
                ], 422);
            }

            $entityLocationId = $entity instanceof Booking ? $entity->location_id : $entity->attraction?->location_id;

            if (!in_array((int) $entityLocationId, $this->staffLocationIds($request), true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'That email was for another location, so it can only be resent from there.',
                ], 403);
            }

            $log->update(['status' => 'pending', 'error_message' => null]);

            if ($log->notifiable_type === 'App\\Models\\Booking') {
                $service->processBookingCreated($entity);
            } else {
                $service->processPurchaseCreated($entity);
            }

            return response()->json([
                'success' => true,
                'message' => 'Notification resent successfully',
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to resend notification',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    protected function getEntityNames(EmailNotification $notification): array
    {
        $entityIds = $notification->entity_ids ?? [];

        if (empty($entityIds)) {
            return ['All ' . ucfirst($notification->entity_type) . 's'];
        }

        if ($notification->entity_type === 'package') {
            return Package::whereIn('id', $entityIds)
                ->pluck('name')
                ->toArray();
        } elseif ($notification->entity_type === 'event') {
            return \App\Models\Event::whereIn('id', $entityIds)
                ->pluck('name')
                ->toArray();
        } else {
            return Attraction::whereIn('id', $entityIds)
                ->pluck('name')
                ->toArray();
        }
    }

    public function sendTest(Request $request, EmailNotification $emailNotification): JsonResponse
    {
        $user = Auth::user();

        if ($emailNotification->company_id !== $user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        if ($denied = $this->denyForeignRecord($emailNotification, 'email notification')) {
            return $denied;
        }

        if ($emailNotification->trigger_type === EmailNotification::TRIGGER_END_OF_DAY_SALES_REPORT
            && !in_array($user->role, ['company_admin', 'owner'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to send a test of this report.',
            ], 403);
        }

        $validated = $request->validate([
            'test_email' => 'required|email',
            'booking_id' => 'nullable|integer',
            'purchase_id' => 'nullable|integer',
            'customer_id' => 'nullable|integer',
            'package_id' => 'nullable|integer',
            'attraction_id' => 'nullable|integer',
            'date' => 'nullable|date',
        ]);

        try {
            if ($emailNotification->isVisitTrigger()) {
                $built = app(VisitFollowUpService::class)->preview($emailNotification);
                $variables = ['company_name' => $built['from_name']];
                $subject = $built['subject'];
                $htmlBody = $built['html'];
            } else {
                $variables = $this->buildSampleVariables($emailNotification, $validated);

                $subject = $this->replaceVariables($emailNotification->getEffectiveSubject(), $variables);
                $body = $this->replaceVariables($emailNotification->getEffectiveBody(), $variables, true);

                $htmlBody = $this->generateHtmlEmail($body);
            }

            $useGmailApi = \App\Services\GmailApiService::enabled();

            if ($useGmailApi) {
                $gmailService = new \App\Services\GmailApiService();
                $gmailService->{in_array($emailNotification->trigger_type, EmailNotificationService::NON_TRANSACTIONAL_TRIGGERS, true) ? 'sendEmail' : 'sendTransactional'}(
                    $validated['test_email'],
                    '[TEST] ' . $subject,
                    $htmlBody,
                    $variables['company_name'] ?? 'Zap Zone',
                    []
                );
            } else {
                \Illuminate\Support\Facades\Mail::html($htmlBody, function ($message) use ($validated, $subject, $variables) {
                    $message->to($validated['test_email'])
                        ->subject('[TEST] ' . $subject)
                        ->from(config('mail.from.address'), $variables['company_name'] ?? config('mail.from.name'));
                });
            }

            return response()->json([
                'success' => true,
                'message' => 'Test email sent successfully to ' . $validated['test_email'],
            ]);

        } catch (\Exception $e) {
            Log::error('Failed to send test notification: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Failed to send test email',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    protected function buildSampleVariables(EmailNotification $notification, array $params = []): array
    {
        if ($notification->isVisitTrigger()) {
            return app(VisitFollowUpService::class)->sampleVariables($notification, $params);
        }

        $company = $notification->company;
        $locationIds = $this->staffLocationIds(request());
        $ownLocation = !$this->isCompanyLevel(Auth::user()) && $locationIds !== []
            ? \App\Models\Location::find($locationIds[0])
            : null;
        $location = $notification->location ?? $ownLocation ?? $company?->locations()->first();

        $common = [
            'company_name' => $company?->company_name ?? 'Sample Company',
            'company_email' => $company?->email ?? 'info@example.com',
            'company_phone' => $company?->phone ?? '(555) 123-4567',
            'company_address' => $company?->address ?? '123 Main St',
            'current_date' => now()->format('F j, Y'),
            'current_year' => (string) now()->year,
            'current_time' => now()->format('g:i A'),
        ] + $this->sampleLocationVariables($location);

        $customer = null;
        if ($customerId = $this->sampleId($params, 'customer_id')) {
            $customer = Customer::whereKey($customerId)
                ->where(fn ($seen) => $seen->whereHas('bookings', fn ($booking) => $booking->whereIn('location_id', $locationIds))
                    ->orWhereHas('attractionPurchases.attraction', fn ($attraction) => $attraction->whereIn('location_id', $locationIds))
                    ->orWhereHas('eventPurchases', fn ($purchase) => $purchase->whereIn('location_id', $locationIds)))
                ->first();
        }

        $booking = null;
        if ($bookingId = $this->sampleId($params, 'booking_id')) {
            $booking = Booking::with(['customer', 'package', 'room', 'addons', 'location'])
                ->whereIn('location_id', $locationIds)
                ->find($bookingId);
            if ($booking && !$customer) {
                $customer = $booking->customer;
            }
            if ($booking?->location) {
                $common = array_merge($common, $this->sampleLocationVariables($booking->location));
            }
        }

        $purchase = null;
        if ($purchaseId = $this->sampleId($params, 'purchase_id')) {
            $purchase = AttractionPurchase::with(['customer', 'attraction.location'])
                ->whereHas('attraction', fn ($attraction) => $attraction->whereIn('location_id', $locationIds))
                ->find($purchaseId);
            if ($purchase && !$customer) {
                $customer = $purchase->customer;
            }
            if ($purchase?->attraction?->location) {
                $common = array_merge($common, $this->sampleLocationVariables($purchase->attraction->location));
            }
        }

        $packageId = $this->sampleId($params, 'package_id');
        $package = $packageId ? Package::whereIn('location_id', $locationIds)->find($packageId) : $booking?->package;

        $attractionId = $this->sampleId($params, 'attraction_id');
        $attraction = $attractionId ? Attraction::whereIn('location_id', $locationIds)->find($attractionId) : $purchase?->attraction;

        if ($customer) {
            $common['customer_name'] = trim($customer->first_name . ' ' . $customer->last_name);
            $common['customer_first_name'] = $customer->first_name ?? '';
            $common['customer_last_name'] = $customer->last_name ?? '';
            $common['customer_email'] = $customer->email ?? '';
            $common['customer_phone'] = $customer->phone ?? '';
        } else {
            $common['customer_name'] = 'John Doe';
            $common['customer_first_name'] = 'John';
            $common['customer_last_name'] = 'Doe';
            $common['customer_email'] = 'john.doe@example.com';
            $common['customer_phone'] = '(555) 111-2222';
        }

        if ($notification->trigger_type === EmailNotification::TRIGGER_END_OF_DAY_SALES_REPORT) {
            $tz = config('app.timezone', 'America/Detroit');
            $dateParam = $params['date'] ?? $params['report_date'] ?? null;
            $reportDate = \Carbon\Carbon::today($tz);
            if (is_string($dateParam) && $dateParam !== '') {
                try {
                    $reportDate = \Carbon\Carbon::parse($dateParam, $tz)->startOfDay();
                } catch (\Throwable) {
                    $reportDate = \Carbon\Carbon::today($tz);
                }
            }
            $reportCompanyName = $company?->company_name ?? config('mail.from.name', 'Zap Zone');

            return array_merge(array_intersect_key($common, array_flip(['company_name', 'current_date', 'current_year'])), app(\App\Services\AccountingReportService::class)
                ->buildDailyReportVariables($reportDate, $reportCompanyName, $notification->company_id));
        }

        $waiverLink = rtrim((string) config('app.frontend_url', config('app.url', '')), '/') . '/waiver/sample';
        $waiver = [
            'waiver_link' => $waiverLink,
            'waiver_section' => app(EmailNotificationService::class)->waiverSectionHtml($waiverLink),
            'waiver_line' => 'To save time at check-in, please complete your waiver before you arrive: ' . $waiverLink,
            'escape_room_checkin_link' => '',
        ];

        $category = EmailNotification::getTriggerCategory($notification->trigger_type);
        $common = match ($category) {
            'payment' => array_diff_key($common, array_flip(['customer_first_name', 'customer_last_name', 'customer_email', 'customer_phone'])),
            'concern' => array_diff_key($common, array_flip(['customer_first_name', 'customer_last_name'])),
            default => $common,
        };

        return array_merge($common, match ($category) {
            'booking' => $this->buildBookingVariables($booking, $package) + $waiver,
            'payment' => $this->samplePaymentVariables(),
            'event' => $this->sampleEventVariables() + $waiver,
            'waiver' => $this->sampleWaiverVariables($waiverLink, $common['company_name']),
            'concern' => $this->sampleConcernVariables($notification),
            default => $this->buildPurchaseVariables($purchase, $attraction) + $waiver,
        });
    }

    protected function sampleId(array $params, string $key): ?int
    {
        $value = $params[$key] ?? null;

        return (is_int($value) || (is_string($value) && ctype_digit($value))) && (int) $value > 0 ? (int) $value : null;
    }

    protected function sampleLocationVariables(?\App\Models\Location $location): array
    {
        return [
            'location_name' => $location?->name ?? 'Sample Location',
            'location_address' => $location
                ? trim(implode(', ', array_filter([$location->address, $location->city, $location->state, $location->zip_code])))
                : '456 Business Ave, City, ST 12345',
            'location_phone' => $location?->phone ?? '(555) 987-6543',
            'location_email' => $location?->email ?? 'location@example.com',
        ];
    }

    protected function samplePaymentVariables(): array
    {
        return [
            'payment_id' => '1001',
            'payment_amount' => '$150.00',
            'payment_method' => 'Card',
            'payment_status' => 'Completed',
            'payment_date' => now()->format('F j, Y g:i A'),
            'payment_transaction_id' => 'TXN-1234567890',
            'payment_reference' => 'BK-2026-00001',
            'payable_type' => 'Booking',
            'payable_id' => '12345',
        ];
    }

    protected function sampleEventVariables(): array
    {
        return [
            'event_reference' => 'EVT-2026-00001',
            'event_name' => 'Trunk or Treat',
            'event_date' => now()->addDays(7)->format('F j, Y'),
            'event_time' => '7:00 PM',
            'event_quantity' => '4',
            'event_status' => 'Confirmed',
            'event_total' => '$60.00',
            'event_amount_paid' => '$60.00',
            'event_balance' => '$0.00',
            'event_booking_fee' => '$0.00',
            'event_paid_with_fee' => '$60.00',
            'event_booking_fee_note' => '',
            'event_notes' => '',
            'event_created_at' => now()->format('F j, Y g:i A'),
        ];
    }

    protected function sampleWaiverVariables(string $waiverLink, string $companyName): array
    {
        return [
            'waiver_link' => $waiverLink,
            'waiver_reference' => 'WV-2026-00001',
            'waiver_status' => 'Signed',
            'waiver_date' => now()->addDays(7)->format('F j, Y'),
            'waiver_title' => 'General Waiver',
            'activity_name' => 'Laser Tag',
            'escape_room_name' => '',
            'escape_room_time' => '',
            'business_legal_name' => $companyName,
        ];
    }

    protected function sampleConcernVariables(EmailNotification $notification): array
    {
        return [
            'concern_kind' => match ($notification->trigger_type) {
                EmailNotification::TRIGGER_CALL_TO_BOOK_REQUESTED => 'Call to book',
                EmailNotification::TRIGGER_SCHEDULE_HELP_REQUESTED => 'Schedule help',
                default => 'Unfinished checkout',
            },
            'concern_message' => 'Do you have anything on Saturday afternoon for 12 kids?',
            'item_name' => 'Ultimate Party Package',
            'preferred_date' => now()->next('Saturday')->format('l, F j, Y'),
            'preferred_time' => '2:30 PM',
            'what_they_wanted' => 'A party for 12 on Saturday afternoon',
            'step_reached' => 'Pick a time',
        ];
    }

    protected function buildBookingVariables(?Booking $booking, ?Package $package): array
    {
        if ($booking) {
            $addonsHtml = '';
            $addonsTotal = 0;
            if ($booking->addons && $booking->addons->count() > 0) {
                $addonParts = [];
                foreach ($booking->addons as $addon) {
                    $qty = $addon->pivot->quantity ?? 1;
                    $price = $addon->pivot->price ?? $addon->price ?? 0;
                    $addonParts[] = e($addon->name) . ' x' . $qty . ' - $' . number_format($price * $qty, 2);
                    $addonsTotal += $price * $qty;
                }
                $addonsHtml = implode('<br>', $addonParts);
            }

            $room = $booking->room;
            $pkg = $package ?? $booking->package;
            $sampleFee = \App\Support\BookingFee::netForPayable(\App\Models\Payment::TYPE_BOOKING, $booking->id);
            $samplePaid = round((float) ($booking->amount_paid ?? 0) + $sampleFee, 2);

            return [
                'booking_id' => (string) $booking->id,
                'booking_reference' => $booking->reference_number ?? 'BK-' . str_pad($booking->id, 6, '0', STR_PAD_LEFT),
                'booking_date' => $booking->booking_date?->format('F j, Y') ?? now()->format('F j, Y'),
                'booking_time' => $booking->start_time?->format('g:i A') ?? '2:00 PM',
                'booking_status' => ucfirst($booking->status ?? 'pending'),
                'booking_participants' => (string) ($booking->participants ?? 1),
                'booking_total' => '$' . number_format($booking->total_amount ?? 0, 2),
                'booking_amount_paid' => '$' . number_format($booking->amount_paid ?? 0, 2),
                'booking_balance' => '$' . number_format(max(0, ($booking->total_amount ?? 0) - ($booking->amount_paid ?? 0)), 2),
                'booking_fee' => '$' . number_format($sampleFee, 2),
                'booking_paid_with_fee' => '$' . number_format($samplePaid, 2),
                'booking_fee_note' => app(EmailNotificationService::class)->bookingFeeNote($sampleFee, $samplePaid, (float) ($booking->total_amount ?? 0)),
                'booking_payment_status' => ucfirst($booking->payment_status ?? 'pending'),
                'booking_payment_method' => ucfirst($booking->payment_method ?? 'cash'),
                'booking_notes' => $booking->notes ?? '',
                'booking_created_at' => $booking->created_at?->format('F j, Y g:i A') ?? now()->format('F j, Y g:i A'),
                'package_name' => $pkg?->name ?? 'Sample Package',
                'booking_kind' => $pkg?->isEscapeRoom() ? 'escape room game' : 'party',
                'booking_kind_title' => $pkg?->isEscapeRoom() ? 'Escape room game' : 'Party',
                'package_description' => $pkg?->description ?? 'Package description',
                'package_duration' => ($pkg?->duration ?? 60) . ' minutes',
                'package_price' => '$' . number_format($pkg?->price ?? 0, 2),
                'package_min_participants' => (string) ($pkg?->min_participants ?? 1),
                'package_max_participants' => (string) ($pkg?->max_participants ?? 10),
                'room_name' => $room?->name ?? 'Room A',
                'room_description' => $room?->description ?? '',
                'addons_list' => $addonsHtml ?: 'None',
                'addons_total' => '$' . number_format($addonsTotal, 2),
                'qr_code' => $this->generateQrCodeHtml($booking->reference_number ?? 'BK-' . $booking->id),
                'qr_code_url' => $booking->qr_code_url ?? config('app.url') . '/api/bookings/' . $booking->id . '/qr',
            ];
        }

        return [
            'booking_id' => '12345',
            'booking_reference' => 'BK-2026-00001',
            'booking_date' => now()->addDays(7)->format('F j, Y'),
            'booking_time' => '2:00 PM',
            'booking_status' => 'Confirmed',
            'booking_participants' => '4',
            'booking_total' => '$150.00',
            'booking_amount_paid' => '$150.00',
            'booking_balance' => '$0.00',
            'booking_fee' => '$0.00',
            'booking_paid_with_fee' => '$150.00',
            'booking_fee_note' => '',
            'booking_payment_status' => 'Paid',
            'booking_payment_method' => 'Credit Card',
            'booking_notes' => 'Birthday party',
            'booking_created_at' => now()->format('F j, Y g:i A'),
            'package_name' => $package?->name ?? 'Sample Package',
            'booking_kind' => $package?->isEscapeRoom() ? 'escape room game' : 'party',
            'booking_kind_title' => $package?->isEscapeRoom() ? 'Escape room game' : 'Party',
            'package_description' => $package?->description ?? 'This is a sample package description.',
            'package_duration' => ($package?->duration ?? 60) . ' minutes',
            'package_price' => '$' . number_format($package?->price ?? 35, 2),
            'package_min_participants' => (string) ($package?->min_participants ?? 2),
            'package_max_participants' => (string) ($package?->max_participants ?? 10),
            'room_name' => 'Room A',
            'room_description' => 'Main gaming room',
            'addons_list' => 'Pizza Party x2 - $30.00<br>Drinks Package x4 - $20.00',
            'addons_total' => '$50.00',
            'qr_code' => $this->generateSampleQrCodeHtml(),
            'qr_code_url' => 'https://example.com/qr/sample.png',
        ];
    }

    protected function buildPurchaseVariables(?AttractionPurchase $purchase, ?Attraction $attraction): array
    {
        if ($purchase) {
            $attr = $attraction ?? $purchase->attraction;

            $sampleFee = \App\Support\BookingFee::netForPayable(\App\Models\Payment::TYPE_ATTRACTION_PURCHASE, $purchase->id);
            $samplePaid = round((float) ($purchase->amount_paid ?? 0) + $sampleFee, 2);

            return [
                'purchase_id' => (string) $purchase->id,
                'purchase_reference' => $purchase->reference_number ?? 'AP-' . str_pad($purchase->id, 6, '0', STR_PAD_LEFT),
                'purchase_date' => $purchase->purchase_date?->format('F j, Y') ?? $purchase->created_at?->format('F j, Y') ?? now()->format('F j, Y'),
                'purchase_visit_date' => ($purchase->scheduled_date ?? $purchase->purchase_date)?->format('l, F j, Y') ?? now()->format('l, F j, Y'),
                'purchase_visit_time' => $purchase->scheduled_time?->format('g:i A') ?? '',
                'purchase_discount' => app(EmailNotificationService::class)->purchaseDiscountText($purchase),
                'purchase_status' => ucfirst($purchase->status ?? 'pending'),
                'purchase_quantity' => (string) ($purchase->quantity ?? 1),
                'purchase_unit_price' => '$' . number_format((float) ($purchase->unit_price ?? $attr?->price ?? 0), 2),
                'purchase_total' => '$' . number_format($purchase->total_amount ?? 0, 2),
                'purchase_amount_paid' => '$' . number_format($purchase->amount_paid ?? 0, 2),
                'purchase_balance' => '$' . number_format(max(0, ($purchase->total_amount ?? 0) - ($purchase->amount_paid ?? 0)), 2),
                'purchase_booking_fee' => '$' . number_format($sampleFee, 2),
                'purchase_paid_with_fee' => '$' . number_format($samplePaid, 2),
                'purchase_booking_fee_note' => app(EmailNotificationService::class)->bookingFeeNote($sampleFee, $samplePaid, (float) ($purchase->total_amount ?? 0)),
                'purchase_payment_method' => ucfirst($purchase->payment_method ?? 'cash'),
                'purchase_notes' => $purchase->notes ?? '',
                'purchase_created_at' => $purchase->created_at?->format('F j, Y g:i A') ?? now()->format('F j, Y g:i A'),
                'attraction_name' => $attr?->name ?? 'Sample Attraction',
                'attraction_description' => $attr?->description ?? '',
                'attraction_price' => '$' . number_format($attr?->price ?? 0, 2),
                'attraction_duration' => ($attr?->duration ?? 30) . ' minutes',
                'qr_code' => $this->generateQrCodeHtml($purchase->reference_number ?? 'AP-' . $purchase->id),
                'qr_code_url' => $purchase->qr_code_url ?? config('app.url') . '/api/attraction-purchases/' . $purchase->id . '/qr',
            ];
        }

        return [
            'purchase_id' => '67890',
            'purchase_reference' => 'AP-2026-00001',
            'purchase_date' => now()->format('F j, Y'),
            'purchase_visit_date' => now()->addDay()->format('l, F j, Y'),
            'purchase_visit_time' => '2:00 PM',
            'purchase_discount' => 'None',
            'purchase_status' => 'Completed',
            'purchase_quantity' => '2',
            'purchase_unit_price' => '$25.00',
            'purchase_total' => '$50.00',
            'purchase_amount_paid' => '$50.00',
            'purchase_balance' => '$0.00',
            'purchase_booking_fee' => '$0.00',
            'purchase_paid_with_fee' => '$50.00',
            'purchase_booking_fee_note' => '',
            'purchase_payment_method' => 'Credit Card',
            'purchase_notes' => '',
            'purchase_created_at' => now()->format('F j, Y g:i A'),
            'attraction_name' => $attraction?->name ?? 'Sample Attraction',
            'attraction_description' => $attraction?->description ?? 'This is a sample attraction description.',
            'attraction_price' => '$' . number_format($attraction?->price ?? 25, 2),
            'attraction_duration' => ($attraction?->duration ?? 30) . ' minutes',
            'qr_code' => $this->generateSampleQrCodeHtml(),
            'qr_code_url' => 'https://example.com/qr/sample.png',
        ];
    }

    protected function generateQrCodeHtml(string $reference): string
    {
        $qrUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=150x150&data=' . urlencode($reference);
        return '<img src="' . e($qrUrl) . '" alt="QR Code" style="width:150px;height:150px;border-radius:8px;">';
    }

    protected function generateSampleQrCodeHtml(): string
    {
        return '<div style="width:150px;height:150px;background:#eee;display:flex;align-items:center;justify-content:center;border-radius:8px;font-size:12px;color:#666;">[QR Code]</div>';
    }

    protected function replaceVariables(string $content, array $variables, bool $escape = false): string
    {
        return TemplatePlaceholders::fill($content, $variables, $escape, EmailNotificationService::HTML_VARIABLES);
    }

    protected function generateHtmlEmail(string $body): string
    {
        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
</head>
<body>
    {$body}
</body>
</html>
HTML;
    }


    public function getDefaults(Request $request): JsonResponse
    {
        $user = Auth::user();

        $company = $user->company;
        if ($company) {
            DefaultEmailNotificationSeeder::seedForCompany($company);
        }

        $query = EmailNotification::where('company_id', $user->company_id)
            ->where('is_default', true)
            ->with(['company', 'location']);

        if ($request->has('trigger_type')) {
            $query->where('trigger_type', $request->trigger_type);
        }

        if ($request->has('entity_type')) {
            $query->where('entity_type', $request->entity_type);
        }

        $defaults = $query->orderBy('name')->get()->map(function ($notification) {
            return [
                'id' => $notification->id,
                'name' => $notification->name,
                'description' => $notification->description,
                'default_key' => $notification->default_key,
                'trigger_type' => $notification->trigger_type,
                'entity_type' => $notification->entity_type,
                'recipient_types' => $notification->recipient_types,
                'subject' => $notification->getEffectiveSubject(),
                'body' => $notification->getEffectiveBody(),
                'is_active' => $notification->is_active,
                'is_default' => true,
                'is_body_customized' => $notification->isBodyCustomized(),
                'is_subject_customized' => $notification->isSubjectCustomized(),
                'default_subject' => $notification->default_subject,
                'include_qr_code' => $notification->include_qr_code,
                'send_before_hours' => $notification->send_before_hours,
                'send_after_hours' => $notification->send_after_hours,
                'updated_at' => $notification->updated_at,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $defaults,
            'available_keys' => EmailNotification::getDefaultKeys(),
        ]);
    }

    public function resetDefault(EmailNotification $emailNotification): JsonResponse
    {
        $user = Auth::user();

        if ($emailNotification->company_id !== $user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        if ($denied = $this->denyForeignRecord($emailNotification, 'email notification')) {
            return $denied;
        }

        if ($refused = $this->companyWideWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        if ($refused = $this->salesReportWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        if (!$emailNotification->is_default) {
            return response()->json([
                'success' => false,
                'message' => 'Only default email notifications can be reset',
            ], 400);
        }

        if ($refused = $this->visitWriteRefusal($emailNotification, $user)) {
            return $refused;
        }

        $emailNotification->resetToDefault();

        $emailNotification->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Email notification reset to default template',
            'data' => [
                'id' => $emailNotification->id,
                'subject' => $emailNotification->getEffectiveSubject(),
                'body' => $emailNotification->getEffectiveBody(),
                'is_body_customized' => false,
                'is_subject_customized' => false,
            ],
        ]);
    }

    public function preview(Request $request, EmailNotification $emailNotification): JsonResponse
    {
        $user = Auth::user();

        if ($emailNotification->company_id !== $user->company_id) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        if ($denied = $this->denyForeignRecord($emailNotification, 'email notification')) {
            return $denied;
        }

        if ($emailNotification->trigger_type === EmailNotification::TRIGGER_END_OF_DAY_SALES_REPORT
            && !in_array($user->role, ['company_admin', 'owner'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to preview this report.',
            ], 403);
        }

        $subject = $request->input('subject', $emailNotification->getEffectiveSubject());
        $body = $request->input('body', $emailNotification->getEffectiveBody());

        if ($emailNotification->isVisitTrigger()) {
            $built = app(VisitFollowUpService::class)->preview(
                $emailNotification,
                is_string($subject) ? $subject : null,
                is_string($body) ? $body : null,
                $request->only(['promo_id', 'review_url', 'from_name'])
            );

            return response()->json([
                'success' => true,
                'data' => [
                    'subject' => $built['subject'],
                    'body' => $built['body'],
                    'html' => $built['html'],
                    'from_name' => $built['from_name'],
                    'variables_used' => $built['variables'],
                ],
            ]);
        }

        $variables = $this->buildSampleVariables($emailNotification, $request->all());

        $processedSubject = $this->replaceVariables($subject, $variables);
        $processedBody = $this->replaceVariables($body, $variables, true);

        $htmlEmail = $this->generateHtmlEmail($processedBody);

        return response()->json([
            'success' => true,
            'data' => [
                'subject' => $processedSubject,
                'body' => $processedBody,
                'html' => $htmlEmail,
                'variables_used' => $variables,
            ],
        ]);
    }

    public function seedDefaults(): JsonResponse
    {
        $user = Auth::user();
        $company = $user->company;

        if (!$company) {
            return response()->json([
                'success' => false,
                'message' => 'Company not found',
            ], 404);
        }

        DefaultEmailNotificationSeeder::seedForCompany($company);

        $defaults = EmailNotification::where('company_id', $company->id)
            ->where('is_default', true)
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Default email notifications seeded successfully',
            'data' => $defaults,
            'count' => $defaults->count(),
        ]);
    }

    private function scrubExcludedEmails(Request $request): void
    {
        if (is_array($request->input('excluded_emails'))) {
            $request->merge(['excluded_emails' => array_map(EmailNotification::scrubEmail(...), $request->input('excluded_emails'))]);
        }
    }

    protected function applyVisitRules(array &$validated, ?EmailNotification $existing, $user): ?JsonResponse
    {
        $trigger = $validated['trigger_type'] ?? $existing?->trigger_type;
        $isVisit = in_array($trigger, EmailNotification::VISIT_TRIGGERS, true);
        $refuse = fn (string $field, string $message) => response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);

        if (!$isVisit || $trigger !== EmailNotification::TRIGGER_VISIT_COMPLETED) {
            if (!empty($validated['promo_id'])) {
                return $refuse('promo_id', 'Only the Thanks for Playing email (Visit Completed) can include a promo code.');
            }

            if (array_key_exists('trigger_type', $validated) || $existing === null) {
                $validated['promo_id'] = null;
            }
        } elseif (!empty($validated['promo_id']) && (int) $validated['promo_id'] !== (int) $existing?->promo_id) {
            $promo = Promo::with('creator')->find((int) $validated['promo_id']);

            if (!$promo || $promo->deleted || !$user?->company_id || !$promo->belongsToCompany((int) $user->company_id)) {
                return $refuse('promo_id', 'Choose one of your company\'s promo codes. The one picked may have been deleted.');
            }

            if ($promo->code_mode === 'unique' || $promo->batch_id) {
                return $refuse('promo_id', 'Codes from a bulk batch work only once each, so they cannot go in an email that every guest gets. Choose a shared code.');
            }
        }

        if (!$isVisit) {
            foreach (['from_name', 'review_url', 'activity_filter'] as $field) {
                if (array_key_exists($field, $validated) || $existing === null) {
                    $validated[$field] = null;
                }
            }

            return null;
        }

        $entityType = $validated['entity_type'] ?? $existing?->entity_type;

        if (!in_array($entityType, [EmailNotification::ENTITY_ALL, EmailNotification::ENTITY_PACKAGE, EmailNotification::ENTITY_EVENT], true)) {
            return $refuse('entity_type', 'Visit emails can apply to every visit, to packages (parties and escape rooms) or to events.');
        }

        $filter = array_key_exists('activity_filter', $validated) ? $validated['activity_filter'] : $existing?->activity_filter;

        if ($filter !== null && $entityType === EmailNotification::ENTITY_EVENT) {
            return $refuse('activity_filter', 'Events are never escape rooms, so leave the escape-room choice on "Every activity" for event emails.');
        }

        $entityIds = array_values(array_unique(array_map('intval', (array) ($validated['entity_ids'] ?? []))));

        if (array_key_exists('entity_ids', $validated) && $entityIds !== [] && in_array($entityType, [EmailNotification::ENTITY_PACKAGE, EmailNotification::ENTITY_EVENT], true)) {
            $model = $entityType === EmailNotification::ENTITY_EVENT ? \App\Models\Event::class : Package::class;
            $owned = $model::withTrashed()
                ->whereIn('id', $entityIds)
                ->whereHas('location', fn ($location) => $location->where('company_id', $user?->company_id))
                ->count();

            if ($owned !== count($entityIds)) {
                return $refuse('entity_ids', 'Choose packages or events from your own company.');
            }
        }

        if (isset($validated['from_name'])) {
            $validated['from_name'] = trim(str_replace(["\r", "\n", "\0"], ' ', (string) $validated['from_name'])) ?: null;
        }

        if ($existing === null || array_key_exists('recipient_types', $validated)) {
            $validated['recipient_types'] = [EmailNotification::RECIPIENT_CUSTOMER];
            $validated['custom_emails'] = [];
            $validated['excluded_emails'] = [];
        }

        $validated['include_qr_code'] = false;
        $validated['send_before_hours'] = null;

        if ($trigger === EmailNotification::TRIGGER_VISIT_FOLLOWUP) {
            $hours = $validated['send_after_hours'] ?? $existing?->send_after_hours ?? EmailNotification::REVIEW_REQUEST_DEFAULT_HOURS;

            if ($hours < 1 || $hours > VisitFollowUpService::MAX_REVIEW_DELAY_HOURS) {
                return $refuse('send_after_hours', 'Send the review request between 1 hour and 30 days (720 hours) after the visit.');
            }

            $validated['send_after_hours'] = (int) $hours;
        } else {
            $validated['send_after_hours'] = null;
        }

        return null;
    }

    protected function isCompanyLevel($user): bool
    {
        return $user !== null && in_array(\App\Http\Middleware\EnsureStaff::effectiveRole($user), ['company_admin', 'admin', 'owner'], true);
    }

    protected function companyWideWriteRefusal(EmailNotification $notification, $user): ?JsonResponse
    {
        if ($notification->location_id !== null || $this->isCompanyLevel($user)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => $notification->is_default
                ? 'This email goes to guests of every location, so only a company admin can change it.'
                : 'This email goes to guests of every location, so only a company admin can change it. Duplicate it to make a version for your location.',
        ], 403);
    }

    protected function salesReportWriteRefusal(EmailNotification $notification, $user): ?JsonResponse
    {
        if ($notification->trigger_type !== EmailNotification::TRIGGER_END_OF_DAY_SALES_REPORT
            || in_array(\App\Http\Middleware\EnsureStaff::effectiveRole($user), ['company_admin', 'owner'], true)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'Only the company owner or a company admin can change the end-of-day sales report.',
        ], 403);
    }

    protected function locationWriteRefusal($user, array &$validated): ?JsonResponse
    {
        if ($this->isCompanyLevel($user)) {
            return null;
        }

        $own = $this->staffLocationIds(request());

        if (empty($validated['location_id'])) {
            $validated['location_id'] = $own[0] ?? $user->location_id;

            return null;
        }

        if (!in_array((int) $validated['location_id'], $own, true)) {
            return response()->json([
                'success' => false,
                'message' => 'You can only set up emails for your own location.',
            ], 403);
        }

        return null;
    }

    protected function visitWriteRefusal(?EmailNotification $existing, $user, ?array &$validated = null): ?JsonResponse
    {
        $trigger = $validated['trigger_type'] ?? $existing?->trigger_type;

        if (!in_array($trigger, EmailNotification::VISIT_TRIGGERS, true) && !$existing?->isVisitTrigger()) {
            return null;
        }

        $deny = fn (string $message) => response()->json(['success' => false, 'message' => $message], 403);
        $role = (string) ($user->role ?? '');

        if (in_array($role, ['company_admin', 'admin'], true)) {
            return null;
        }

        if ($role !== 'location_manager' || !$user->location_id) {
            return $deny('Only a manager or company admin can change the follow-up emails.');
        }

        if ($existing && (int) $existing->location_id !== (int) $user->location_id) {
            return $deny($existing->location_id === null
                ? 'This email goes to guests of every location, so only a company admin can change it. Duplicate it to make a version for your location.'
                : 'This email belongs to another location.');
        }

        if ($validated !== null && array_key_exists('location_id', $validated) && (int) $validated['location_id'] !== (int) $user->location_id) {
            if ($validated['location_id'] !== null) {
                return $deny('You can only set up follow-up emails for your own location.');
            }

            $validated['location_id'] = (int) $user->location_id;
        }

        return null;
    }

    protected function promoSummary(EmailNotification $notification): ?array
    {
        if ($notification->trigger_type !== EmailNotification::TRIGGER_VISIT_COMPLETED) {
            return null;
        }

        return app(VisitFollowUpService::class)->promoInfo(
            $notification,
            (int) $notification->company_id,
            $notification->location_id ? (int) $notification->location_id : null,
            $notification->location?->name
        );
    }

    protected function resendVisitLog(EmailNotification $notification, $log, $entity, $user): JsonResponse
    {
        if (!$user instanceof \App\Models\User || $this->denyForeignRecord($entity, 'visit') !== null) {
            return response()->json(['success' => false, 'message' => 'You do not have access to this visit.'], 403);
        }

        $visitType = match (true) {
            $entity instanceof Booking => VisitFollowUp::VISIT_BOOKING,
            $entity instanceof \App\Models\EventPurchase => VisitFollowUp::VISIT_EVENT_PURCHASE,
            $entity instanceof \App\Models\EscapeRoomSession => VisitFollowUp::VISIT_ESCAPE_ROOM_GAME,
            default => null,
        };

        $row = $visitType && VisitFollowUp::isAvailable()
            ? VisitFollowUp::forVisit($visitType, (int) $entity->id)
                ->where('kind', $notification->trigger_type === EmailNotification::TRIGGER_VISIT_FOLLOWUP ? VisitFollowUp::KIND_REVIEW : VisitFollowUp::KIND_THANKS)
                ->where('recipient_email', strtolower(trim((string) $log->recipient_email)))
                ->first()
            : null;

        if (!$row && $entity instanceof \App\Models\EscapeRoomSession) {
            return response()->json([
                'success' => false,
                'message' => 'This email carried an escape-room group photo. Resend it to the player from the escape-room game screen.',
            ], 422);
        }

        if (!$row) {
            return response()->json(['success' => false, 'message' => 'The follow-up for this email could not be found.'], 404);
        }

        try {
            $row = app(VisitFollowUpService::class)->sendNow($row, $user);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => $row->status === VisitFollowUp::STATUS_SENT,
            'message' => $row->status === VisitFollowUp::STATUS_SENT
                ? 'Email sent again.'
                : ($row->error ?: 'The email could not be sent.'),
        ], $row->status === VisitFollowUp::STATUS_SENT ? 200 : 422);
    }

    public function getDefaultKeys(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => EmailNotification::getDefaultKeys(),
        ]);
    }
}
