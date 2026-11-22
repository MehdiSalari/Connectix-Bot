<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\Panel;
use App\Services\Panels\BundleService;
use App\Services\Panels\PanelNodeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Bundle inventory and guarded operator actions for administrators. */
class AdminBundleController extends Controller
{
    public function index(Request $request): View
    {
        $queryText = trim((string) $request->query('q', ''));
        $query = Bundle::query()->with('members')->orderByDesc('id');
        if ($queryText !== '') {
            $bundleId = preg_match('/^BN(\d+)$/i', $queryText, $matches) === 1 ? (int) $matches[1] : null;
            $query->where(function ($builder) use ($queryText, $bundleId): void {
                $builder->where('username', 'like', '%'.$queryText.'%')
                    ->orWhere('chat_id', 'like', '%'.$queryText.'%');
                if (ctype_digit($queryText)) {
                    $builder->orWhere('id', (int) $queryText)->orWhere('payment_id', (int) $queryText);
                }
                if ($bundleId !== null) {
                    $builder->orWhere('id', $bundleId);
                }
            });
        }

        $bundles = $query->paginate(25)->withQueryString();
        $panelIds = $bundles->getCollection()->flatMap(fn (Bundle $bundle) => $bundle->members->pluck('panel_id'))
            ->merge($bundles->getCollection()->pluck('primary_panel_id'))
            ->unique()
            ->all();
        $panelNames = Panel::query()->whereIn('id', $panelIds)->pluck('name', 'id');

        return view('admin.bundles.index', [
            'active' => 'bundles',
            'title' => 'سرویس‌های چندپنلی',
            'bundles' => $bundles,
            'panelNames' => $panelNames,
            'availablePanels' => Panel::query()->whereIn('type', array_keys(PanelNodeService::TYPES))
                ->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'queryText' => $queryText,
        ]);
    }

    public function sync(BundleService $bundles, int $bundle): RedirectResponse
    {
        try {
            $synced = $bundles->syncNow('BN'.$bundle);

            return back()->with($synced ? 'status' : 'warning', $synced ? 'همگام‌سازی Bundle انجام شد.' : 'همگام‌سازی انجام نشد؛ قفل هم‌زمانی یا خطای GET را بررسی کنید.');
        } catch (\Throwable $exception) {
            return back()->withErrors(['bundle' => $exception->getMessage()]);
        }
    }

    public function addMember(Request $request, BundleService $bundles, int $bundle): RedirectResponse
    {
        $data = $request->validate(['panel_id' => ['required', 'integer', 'min:1']]);
        try {
            $bundles->addMember('BN'.$bundle, (int) $data['panel_id']);

            return back()->with('status', 'پنل به Bundle اضافه شد.');
        } catch (\Throwable $exception) {
            return back()->withErrors(['bundle' => $exception->getMessage()]);
        }
    }

    public function removeMember(Request $request, BundleService $bundles, int $bundle): RedirectResponse
    {
        $data = $request->validate(['panel_id' => ['required', 'integer', 'min:1']]);
        try {
            $bundles->removeMember('BN'.$bundle, (int) $data['panel_id']);

            return back()->with('status', 'عضو پس از تأیید حذف اکانت خارجی از Bundle خارج شد.');
        } catch (\Throwable $exception) {
            return back()->withErrors(['bundle' => $exception->getMessage()]);
        }
    }
}
