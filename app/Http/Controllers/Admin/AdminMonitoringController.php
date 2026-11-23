<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Monitoring\CronMonitor;
use App\Services\Monitoring\FloodGuard;
use App\Services\Monitoring\HealthMonitorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Primary-admin-only health, scheduler and flood-protection controls. */
class AdminMonitoringController extends Controller
{
    public function index(Request $request, HealthMonitorService $health, FloodGuard $flood, CronMonitor $cron): View
    {
        abort_unless((bool) $request->user('admin')?->is_primary, 403);

        return view('admin.monitoring.index', [
            'active' => 'monitoring', 'title' => 'پایش و محافظ اسپم',
            'health' => $health->snapshot(), 'flood' => $flood->settings(), 'cron' => $cron->all(),
        ]);
    }

    public function store(Request $request, HealthMonitorService $health, FloodGuard $flood): RedirectResponse
    {
        abort_unless((bool) $request->user('admin')?->is_primary, 403);
        $data = $request->validate([
            'form' => ['required', 'in:health,flood'],
            'on' => ['nullable', 'boolean'], 'interval' => ['required_if:form,health', 'integer', 'min:2', 'max:120'],
            'window' => ['required_if:form,health', 'integer', 'min:5', 'max:720'], 'rate' => ['required_if:form,health', 'integer', 'min:10', 'max:100'],
            'min_orders' => ['required_if:form,health', 'integer', 'min:2', 'max:100'], 'streak' => ['required_if:form,health', 'integer', 'min:2', 'max:20'],
            'panel_fails' => ['required_if:form,health', 'integer', 'min:1', 'max:10'], 'cooldown' => ['required_if:form,health', 'integer', 'min:5', 'max:1440'],
            'recovery' => ['nullable', 'boolean'], 'target' => ['required_if:form,health', 'in:main,all'],
            'max' => ['required_if:form,flood', 'integer', 'min:3', 'max:200'], 'flood_window' => ['required_if:form,flood', 'integer', 'min:2', 'max:120'], 'block' => ['required_if:form,flood', 'integer', 'min:10', 'max:3600'],
        ]);

        if ($data['form'] === 'health') {
            $health->save($data + ['on' => $request->boolean('on'), 'recovery' => $request->boolean('recovery')]);
        } else {
            $flood->save($request->boolean('on'), (int) $data['max'], (int) $data['flood_window'], (int) $data['block']);
        }

        return redirect()->route('admin.monitoring.index')->with('success', 'تنظیمات پایش ذخیره شد.');
    }

    public function checkNow(Request $request, HealthMonitorService $health): RedirectResponse
    {
        abort_unless((bool) $request->user('admin')?->is_primary, 403);
        $health->check();

        return redirect()->route('admin.monitoring.index')->with('success', 'بررسی سلامت اجرا شد.');
    }
}
