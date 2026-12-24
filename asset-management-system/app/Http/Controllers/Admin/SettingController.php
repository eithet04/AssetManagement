<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSettingRequest;
use App\Models\CompanySetting;
use Illuminate\Http\RedirectResponse;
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

    public function update(UpdateSettingRequest $request): RedirectResponse
    {
        CompanySetting::query()->updateOrCreate(['id' => 1], $request->validated());

        return to_route('admin.settings')->with('status', 'Company settings saved.');
    }
}
