<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SettingController extends Controller
{
    public function index(): View
    {
        return view('admin.management', [
            'section' => 'settings',
            'pageTitle' => 'Settings',
            'settings' => CompanySetting::query()->firstOrCreate(['id' => 1]),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'timezone' => ['sometimes', 'timezone'],
            'currency' => ['required', 'string', 'size:3', 'alpha'],
        ]);

        CompanySetting::query()->updateOrCreate(['id' => 1], $validated);

        return to_route('admin.settings')->with('status', 'Company settings saved.');
    }
}
