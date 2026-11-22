<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Connectix\ConnectixAccountService;
use App\Services\Connectix\ConnectixService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class AdminConnectixAccountController extends Controller
{
    public function __construct(
        private readonly ConnectixAccountService $accounts,
        private readonly ConnectixService $connectix,
    ) {}

    public function index(): View
    {
        return view('admin.connectix-accounts.index', [
            'active' => 'connectix-accounts',
            'title' => 'حساب‌های فروشنده Connectix',
            'accounts' => $this->accounts->all(),
            'legacyFallback' => $this->accounts->hasLegacyFallback(),
            'baseUrl' => (string) config('connectix_bot.connectix.base_url'),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'id' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:100'],
            'secret' => [$request->filled('id') ? 'nullable' : 'required', 'string', 'max:10000'],
            'is_active' => ['nullable', 'boolean'],
            'priority' => ['required', 'integer'],
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput($request->except('secret'));
        }

        $validated = $validator->validated();

        $id = isset($validated['id']) ? (int) $validated['id'] : null;
        $error = $this->accounts->save($id, $validated);
        if ($error !== null) {
            return back()->withInput($request->except('secret'))->with('error', $error);
        }

        return redirect()->route('admin.connectix-accounts.index')->with('success', 'حساب فروشنده ذخیره شد.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $validated = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $result = $this->accounts->delete((int) $validated['id']);

        return redirect()->route('admin.connectix-accounts.index')
            ->with($result['ok'] ? 'success' : 'error', $result['msg']);
    }

    public function test(Request $request): RedirectResponse
    {
        $validated = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $token = $this->accounts->tokenForTesting((int) $validated['id']);
        if ($token === null) {
            return redirect()->route('admin.connectix-accounts.index')->with('error', 'توکن حساب پیدا نشد.');
        }

        $ok = $this->connectix->verifySellerToken($token);

        return redirect()->route('admin.connectix-accounts.index')->with(
            $ok ? 'success' : 'error',
            $ok ? 'اتصال حساب فروشنده موفق بود.' : 'توکن یا اتصال Seller API تأیید نشد.'
        );
    }
}
