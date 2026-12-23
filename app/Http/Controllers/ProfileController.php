<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\House;
use App\Models\User;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user();
        
        return Inertia::render('Profile/Edit', [
            'mustVerifyEmail' => $user instanceof MustVerifyEmail,
            'status' => session('status'),
            'houses' => $user->houses()
                ->get()
                ->map(fn (House $house) => [
                    'id' => $house->id,
                    'code' => $house->code,
                    'name' => $house->name,
                    'description' => $house->description,
                    'role' => $house->pivot->role,
                    'is_active' => $user->active_house_id === $house->id,
                ]),
            'active_house_id' => $user->active_house_id,
            'weekly_summary' => (bool) $user->weekly_summary,
        ]);
    }

    /** Liga ou desliga o resumo semanal por e-mail. */
    public function updateNotifications(Request $request): RedirectResponse
    {
        $validated = $request->validate(['weekly_summary' => ['required', 'boolean']]);

        $request->user()->update($validated);

        return back()->with('success', $validated['weekly_summary']
            ? 'Resumo semanal ligado.'
            : 'Resumo semanal desligado.');
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        $this->ensureNotSoleAdminOfSharedHouse($user);

        Auth::logout();

        $this->deleteUserWithOwnHouses($user);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }

    public function destroyWithHouse(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        $house = $user->getCurrentHouse();

        if (! $house) {
            return Redirect::route('profile.edit')
                ->with('error', 'Nenhuma casa ativa encontrada para exclusão.');
        }

        $membership = $user->houses()
            ->where('houses.id', $house->id)
            ->first();

        if (! $membership || $membership->pivot->role !== 'admin') {
            return Redirect::route('profile.edit')
                ->with('error', 'Somente administradores podem excluir a casa ativa junto com a conta.');
        }

        if ($house->users()->count() !== 1) {
            return Redirect::route('profile.edit')
                ->with('error', 'A casa ativa só pode ser excluída quando apenas o seu usuário estiver vinculado a ela.');
        }

        $this->ensureNotSoleAdminOfSharedHouse($user);

        Auth::logout();

        // A casa ativa tem so este usuario, entao e removida junto com as demais
        // casas em que ele era o unico membro.
        $this->deleteUserWithOwnHouses($user);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }

    /**
     * Casa com outros membros nao pode ficar sem administrador: o usuario
     * precisa passar a administracao (ou sair da casa) antes de excluir a conta.
     */
    private function ensureNotSoleAdminOfSharedHouse(User $user): void
    {
        $house = $user->houses()
            ->wherePivot('role', 'admin')
            ->get()
            ->first(function (House $house) use ($user) {
                $otherMembers = $house->users()->where('users.id', '!=', $user->id);

                return (clone $otherMembers)->exists()
                    && ! $otherMembers->wherePivot('role', 'admin')->exists();
            });

        if ($house) {
            throw ValidationException::withMessages([
                'password' => sprintf(
                    'Você é o único administrador da casa "%s", que tem outros membros. Torne outro membro administrador ou saia da casa antes de excluir a conta.',
                    $house->name,
                ),
            ]);
        }
    }

    /**
     * Exclui o usuario e as casas em que ele era o unico membro: sem membros,
     * a casa ficaria orfa (sem administrador) com os dados da familia.
     */
    private function deleteUserWithOwnHouses(User $user): void
    {
        $ownHouses = $user->houses()
            ->withCount('users')
            ->get()
            ->filter(fn (House $house) => (int) $house->users_count === 1);

        DB::transaction(function () use ($ownHouses, $user) {
            foreach ($ownHouses as $house) {
                $house->delete();
            }

            $user->delete();
        });
    }
}
