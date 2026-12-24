<?php

namespace App\Http\Controllers;

use App\Models\SupportConversation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SupportController extends Controller
{
    private function isAdmin(Request $request): bool
    {
        return $request->user()?->is_active && $request->user()?->role?->slug === User::ROLE_ADMIN;
    }

    private function authorizeConversation(Request $request, SupportConversation $conversation): void
    {
        abort_unless($this->isAdmin($request)
            || ($request->user() && $conversation->user_id === $request->user()->id)
            || in_array($conversation->id, $request->session()->get('support_conversations', []), true), 403);
    }

    public function index(Request $request): View
    {
        $admin = $this->isAdmin($request);
        $conversations = SupportConversation::query()
            ->when(! $admin, fn ($query) => $query->where(function ($query) use ($request): void {
                $query->whereIn('id', $request->session()->get('support_conversations', []));
                if ($request->user()) {
                    $query->orWhere('user_id', $request->user()->id);
                }
            }))
            ->latest('updated_at')->latest('id')->paginate(15);
        $administrators = User::query()->where('is_active', true)
            ->whereHas('role', fn ($query) => $query->where('slug', User::ROLE_ADMIN))
            ->orderBy('name')->get(['name', 'email']);

        return view('support.index', compact('admin', 'conversations', 'administrators'));
    }

    public function store(Request $request): RedirectResponse
    {
        abort_if($this->isAdmin($request), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
        ]);
        $conversation = DB::transaction(function () use ($request, $data): SupportConversation {
            $conversation = SupportConversation::create([
                'user_id' => $request->user()?->id,
                'name' => $request->user()?->name ?? $data['name'],
                'email' => $request->user()?->email ?? $data['email'],
                'subject' => $data['subject'],
            ]);
            $conversation->messages()->create(['user_id' => $request->user()?->id, 'body' => $data['body']]);

            return $conversation;
        });
        $ids = $request->session()->get('support_conversations', []);
        $ids[] = $conversation->id;
        $request->session()->put('support_conversations', $ids);

        return to_route('support.show', $conversation)->with('status', 'Your message has been sent to the administrators.');
    }

    public function show(Request $request, SupportConversation $conversation): View
    {
        $this->authorizeConversation($request, $conversation);
        $conversation->load('messages.user');

        return view('support.show', ['conversation' => $conversation, 'admin' => $this->isAdmin($request)]);
    }

    public function reply(Request $request, SupportConversation $conversation): RedirectResponse
    {
        $this->authorizeConversation($request, $conversation);
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        DB::transaction(function () use ($request, $conversation, $data): void {
            $locked = SupportConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            if (! $this->isAdmin($request) && ! $locked->messages()->get()->last()?->from_admin) {
                throw ValidationException::withMessages([
                    'body' => 'Please wait for an administrator to reply before sending another message.',
                ]);
            }
            $locked->messages()->create([
                'user_id' => $request->user()?->id,
                'from_admin' => $this->isAdmin($request),
                'body' => $data['body'],
            ]);
            $locked->update(['status' => 'open', 'updated_at' => now()]);
        });

        return to_route('support.show', $conversation)->with('status', 'Reply sent.');
    }

    public function status(Request $request, SupportConversation $conversation): RedirectResponse
    {
        abort_unless($this->isAdmin($request), 403);
        $data = $request->validate(['status' => ['required', Rule::in(['open', 'resolved'])]]);
        DB::transaction(function () use ($conversation, $data): void {
            SupportConversation::query()->lockForUpdate()->findOrFail($conversation->id)->update($data);
        });

        return to_route('support.show', $conversation)->with('status', 'Conversation updated.');
    }
}
