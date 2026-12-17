<?php

namespace App\Http\Controllers\Firm;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRecruitRequest;
use App\Models\User;
use App\Notifications\SystemActivityNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Auth\Events\Registered;
class RecruitController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        Gate::authorize('view',User::class);

        request()->validate([
            'direction' => ['in:asc,desc'],
            'field' => ['in:id,name']
        ]);

        $query = User::query()->where('recruiter_from_firm_id', auth()->user()->id)
            ->withCount([
                'projectsRecruits as projects_count',
                'applicationsRecruits as applications_count',
                'applicationsRecruits as yes_count' => function ($query) {
                    $query->where('status', 'yes');
                }
            ]);

        $query->when(request()->has(['field', 'direction']), function ($q) {
            $q->orderBy(request('field'), request('direction'));
        });

        $users = $query->paginate(4)->withQueryString();

        $users->getCollection()->transform(function ($user) {
            $user->quality = $user->applications_count > 0
                ? round(($user->yes_count / $user->applications_count) * 100, 1)
                : 0;
            return $user;
        });

        return inertia()->render('Recruits/Index', [
            'users' => $users,
            'filters' => request()->only(['field', 'direction'])
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        Gate::authorize('create',User::class);
        return inertia()->render('Recruits/Create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreRecruitRequest $request)
    {
        Gate::authorize('create',User::class);
        $user =  User::create([
            'name' => $request->userData()['name'],
            'email' => $request->userData()['email'],
            'recruiter_from_firm_id' => $request->userData()['recruiter_from_firm_id'],
            'recruiter_phone' => $request->userData()['recruiter_phone'],
            'color' => $request->userData()['color'],
            'password' => Hash::make($request->userData()['password']),
        ]);
        // Dodaj tę linię, aby wysłać maila weryfikacyjnego
        event(new Registered($user));
        $user->assignRole('recruit');
        \Illuminate\Support\Facades\Cache::forget("user_" . auth()->id() . "_recruits");

        if (isset($request->userData()['photo'])) {
            $user->updateProfilePhoto($request->userData()['photo']);
        }

        $admins = User::role('admin')->get();
        Notification::send($admins, new SystemActivityNotification([
            'type' => 'recruit_created',
            'user_id' => $user->id,
            'user_name' => $user->name,
            'role' => 'recruit',
            'creator_id' => auth()->id(),
            'creator_name' => auth()->user()->name,
        ]));

        session()->flash('flash.banner', __('translate.addedRecruit'));
        session()->flash('flash.bannerStyle', 'success');
        return to_route('recruits.index');

    }

    /**
     * Display the specified resource.
     */
    public function show(User $user)
    {

    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(User $recruit)
    {
        Gate::authorize('update', $recruit);
        return inertia()->render('Recruits/Edit',['recruit'=>$recruit]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(StoreRecruitRequest $request, User $recruit)
    {
        Gate::authorize('update', $recruit);
        $recruit->update([
            'name' => $request->userData()['name'],
            'email' => $request->userData()['email'],
            'recruiter_from_firm_id' => $request->userData()['recruiter_from_firm_id'],
            'recruiter_phone' => $request->userData()['recruiter_phone'],
            'user_blocked' => $request->userData()['user_blocked'] ? now() :  NULL,
            'color' => $request->userData()['color'],
            'password' => !is_null($request->userData()['password']) ? Hash::make($request->userData()['password']) : $recruit->password,
        ]);
        \Illuminate\Support\Facades\Cache::forget("user_" . auth()->id() . "_recruits");

        if (isset($request->userData()['photo'])) {
            $recruit->updateProfilePhoto($request->userData()['photo']);
        }

        session()->flash('flash.banner', __('translate.updateRecruit'));
        session()->flash('flash.bannerStyle', 'success');

    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(User $recruit)
    {
        Gate::authorize('delete',$recruit);

        if ($this->hasLinkedData($recruit)) {
            session()->flash('flash.banner', __('translate.deleteRecruitBlocked'));
            session()->flash('flash.bannerStyle', 'danger');
            return back();
        }

        $recruit->delete();
        \Illuminate\Support\Facades\Cache::forget("user_" . auth()->id() . "_recruits");
        session()->flash('flash.banner', __('translate.deleteRecruit'));
        session()->flash('flash.bannerStyle', 'success');
        return to_route('recruits.index');
    }

    /**
     * Czy rekruter ma dane, które przy usunięciu konta zablokowałyby zapytanie (klucze bez ON DELETE)
     * albo zostałyby skasowane kaskadowo razem z nim (aplikacje, kandydaci, wiadomości).
     * Takiego rekrutera firma powinna zablokować zamiast usuwać.
     */
    private function hasLinkedData(User $recruit): bool
    {
        $id = $recruit->id;

        $checks = [
            ['projects', ['user_id', 'recruiter_id']],
            ['aplications', ['recruiter_id', 'opened_by_user_id', 'status_changed_by_user_id']],
            ['candidates', ['created_by_id']],
            ['candidate_questions', ['created_by_id']],
            ['tags', ['user_id']],
            ['conversations', ['employer_id']],
            ['messages', ['sender_id']],
            ['articles', ['user_id']],
            ['banners', ['user_id']],
            ['orders', ['user_id']],
            ['transactions', ['user_id']],
            ['change_products', ['user_id']],
            ['users', ['recruiter_from_firm_id']],
        ];

        foreach ($checks as [$table, $columns]) {
            $exists = DB::table($table)
                ->where(function ($q) use ($columns, $id) {
                    foreach ($columns as $column) {
                        $q->orWhere($column, $id);
                    }
                })
                ->exists();

            if ($exists) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delete the recruit's profile photo.
     */
    public function destroyPhoto(User $recruit)
    {
        Gate::authorize('update', $recruit);

        $recruit->deleteProfilePhoto();

        return back(303);
    }
}
