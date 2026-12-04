<?php

namespace App\Http\Middleware;

use App\Services\Identity\NavigationMenuService;
use App\Services\Identity\UserAdministrationAccess;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user()?->only(['name', 'email']),
            ],
            'userDirectoryPreview' => app(UserAdministrationAccess::class)->canView($request->user()),
            'visibleMenuKeys' => $request->user() === null
                ? []
                : app(NavigationMenuService::class)->visibleKeys($request->user()),
            'correctionNoticeCount' => fn () => $request->user() !== null && app()->environment(['local', 'testing'])
                && \Illuminate\Support\Facades\Schema::hasTable('leave_correction_notices')
                ? \Illuminate\Support\Facades\DB::table('leave_correction_notices')->where('recipient_id', $request->user()->id)->whereNull('read_at')->count()
                    + (\Illuminate\Support\Facades\Schema::hasTable('leave_el_evidence_notices')
                        ? \Illuminate\Support\Facades\DB::table('leave_el_evidence_notices')->where('recipient_id', $request->user()->id)->whereNull('read_at')->count() : 0)
                    + (\Illuminate\Support\Facades\Schema::hasTable('leave_calendar_review_notices')
                        ? \Illuminate\Support\Facades\DB::table('leave_calendar_review_notices')->where('recipient_id', $request->user()->id)->whereNull('read_at')->count() : 0)
                    + (\Illuminate\Support\Facades\Schema::hasTable('leave_calendar_approved_notices')
                        ? \Illuminate\Support\Facades\DB::table('leave_calendar_approved_notices')->where('recipient_id', $request->user()->id)->whereNull('read_at')->count() : 0)
                    + (\Illuminate\Support\Facades\Schema::hasTable('leave_calendar_notices')
                        ? \Illuminate\Support\Facades\DB::table('leave_calendar_notices')->where('recipient_id', $request->user()->id)->whereNull('read_at')->count() : 0)
                    + (\Illuminate\Support\Facades\Schema::hasTable('leave_pending_reminder_notices')
                        ? \Illuminate\Support\Facades\DB::table('leave_pending_reminder_notices')->where('recipient_id', $request->user()->id)->whereNull('read_at')->count() : 0)
                    + (\Illuminate\Support\Facades\Schema::hasTable('leave_unit_transfer_notices')
                        ? \Illuminate\Support\Facades\DB::table('leave_unit_transfer_notices')->where('recipient_id', $request->user()->id)->whereNull('read_at')->count() : 0)
                : null,
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }
}
