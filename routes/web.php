<?php

use App\Http\Controllers\Api\GeographyController;
use App\Http\Controllers\Web\AccountPasswordController;
use App\Http\Controllers\Web\Admin\AdminController;
use App\Http\Controllers\Web\Admin\CommandCentreController;
use App\Http\Controllers\Web\Admin\CoordinatorController;
use App\Http\Controllers\Web\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Web\Admin\IncidentDeskController;
use App\Http\Controllers\Web\Admin\PersonReportController;
use App\Http\Controllers\Web\Admin\PhoneLineController;
use App\Http\Controllers\Web\Admin\SettingsController;
use App\Http\Controllers\Web\Admin\SlideController;
use App\Http\Controllers\Web\Admin\XPostController;
use App\Http\Controllers\Web\AuthController;
use App\Http\Controllers\Web\FieldWorkController;
use App\Http\Controllers\Web\IncidentController;
use App\Http\Controllers\Web\JoinController;
use App\Http\Controllers\Web\LandingController;
use App\Http\Controllers\Web\MapController;
use App\Http\Controllers\Web\MembershipController;
use App\Http\Controllers\Web\NewsController;
use App\Http\Controllers\Web\PublicController;
use App\Http\Controllers\Web\Staff\CalendarController;
use App\Http\Controllers\Web\Staff\CanvasserController;
use App\Http\Controllers\Web\Staff\DashboardController;
use App\Http\Controllers\Web\Staff\EmpowermentController;
use App\Http\Controllers\Web\Staff\LeaderboardController;
use App\Http\Controllers\Web\Staff\LiveMapController;
use App\Http\Controllers\Web\Staff\MemberController;
use App\Http\Controllers\Web\Staff\MemberMapController;
use App\Http\Controllers\Web\Staff\PostController;
use App\Http\Controllers\Web\Staff\TeamController;
use Illuminate\Support\Facades\Route;

Route::get('/', LandingController::class)->name('home');
Route::get('privacy', [PublicController::class, 'privacy'])->name('privacy');
Route::get('whatsapp', [PublicController::class, 'whatsapp'])->name('whatsapp');
Route::get('news', [NewsController::class, 'index'])->name('news.index');
Route::get('news/{slug}', [NewsController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('news.show');
Route::get('verify/{token}', [PublicController::class, 'verify'])->middleware('throttle:60,1,verify')->name('verify');

// Public geography lookups for the sign-up form (the API versions need a token).
Route::middleware(['throttle:geo', 'cache.headers:public;max_age=600'])->prefix('geo')->group(function () {
    Route::get('states/{state}/lgas', [GeographyController::class, 'lgas'])->name('geo.lgas');
    Route::get('lgas/{lga}/wards', [GeographyController::class, 'wards'])->name('geo.wards');
    Route::get('wards/{ward}/polling-units', [GeographyController::class, 'pollingUnits'])->name('geo.polling-units');
});

// Homepage map: members per state (aggregate counts only), cached.
Route::get('map/states.json', [MapController::class, 'states'])->middleware('throttle:geo')->name('map.states');
Route::get('map/lgas.json', [MapController::class, 'siteLgas'])->middleware('throttle:geo')->name('map.site-lgas');

// Sign-up.
Route::get('join', [JoinController::class, 'show'])->name('join');
Route::post('join/check/{step}', [JoinController::class, 'check'])->middleware(['guest', 'throttle:join-check'])->name('join.check');
Route::post('join', [JoinController::class, 'store'])->middleware(['guest', 'throttle:join'])->name('join.store');

// Sign-in.
Route::middleware('guest')->group(function () {
    Route::get('login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::get('forgot-password', [AuthController::class, 'showForgot'])->name('password.request');
    Route::post('forgot-password', [AuthController::class, 'sendResetLink'])->middleware('throttle:password-reset')->name('password.email');
    Route::get('reset-password/{token}', [AuthController::class, 'showReset'])->name('password.reset');
    Route::post('reset-password', [AuthController::class, 'reset'])->middleware('throttle:password-reset')->name('password.update');
});
Route::post('logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

Route::middleware(['auth', 'active'])->group(function () {
    // Where a coordinator or polling unit agent was when they signed in (sent once by the page after sign-in).
    Route::post('login-location', [AuthController::class, 'loginLocation'])->middleware('throttle:10,1,login-location')->name('login-location');
    // Staff given a temporary password choose their own first.
    Route::get('account/password', [AccountPasswordController::class, 'edit'])->name('account.password');
    Route::put('account/password', [AccountPasswordController::class, 'update'])->name('account.password.update');

    // The homepage "Empowerment" button. Guests are sent to sign in first and come back here.
    Route::get('empowerment', [PublicController::class, 'empowerment'])->middleware('feature:empowerment')->name('empowerment');

    // Empowerment photos: the member themselves, or staff who can see that member.
    Route::get('empowerment/{report}/photo', [EmpowermentController::class, 'photo'])->middleware('feature:empowerment')->name('empowerment.photo');

    // Members (including canvassers).
    // Imported members land here first: own password, gender, age range and consent.
    Route::middleware('role:member')->prefix('membership/setup')->name('membership.setup')->controller(MembershipController::class)->group(function () {
        Route::get('/', 'setup');
        Route::put('/', 'completeSetup')->name('.complete');
    });

    Route::middleware(['role:member', 'member.setup'])->prefix('membership')->name('membership.')->controller(MembershipController::class)->group(function () {
        Route::get('/', 'home')->name('home');
        Route::get('welcome', 'welcome')->name('welcome');
        Route::get('card', 'card')->name('card');
        Route::put('card/details', 'updateDetails')->name('details.update');
        Route::put('card/identity', 'updateIdentity')->name('identity.update');
        Route::put('card/password', 'updatePassword')->name('password.update');
        Route::post('canvasser', 'applyCanvasser')->middleware('feature:agent_signup')->name('canvasser.apply');
        Route::get('events', 'events')->name('events');
        Route::put('location', 'updateLocation')->middleware('throttle:20,1,location.update')->name('location.update');
        Route::delete('location', 'destroyLocation')->name('location.destroy');
        Route::get('empowerment', 'empowerment')->middleware('feature:empowerment')->name('empowerment');
        Route::post('empowerment', 'storeEmpowerment')->middleware(['feature:empowerment', 'throttle:20,60,empowerment.store'])->name('empowerment.store');
        Route::get('campaign-dp', 'dp')->name('dp');
    });

    // Members and agents report incidents to the command centre.
    Route::middleware(['role:member', 'member.setup'])->prefix('membership/incidents')->name('membership.incidents')->controller(IncidentController::class)->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store')->middleware('throttle:incidents')->name('.store');
        Route::post('{incident}/updates', 'storeUpdate')->middleware('throttle:incidents')->name('.updates.store');
    });
    Route::get('incidents/photos/{photo}', [IncidentController::class, 'photo'])->name('incidents.photos.show');

    // Field work for approved canvassers: location sharing only between Start shift and End shift.
    Route::middleware(['role:member', 'member.setup'])->prefix('membership/field')->name('membership.field.')->controller(FieldWorkController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('consent', 'acceptConsent')->name('consent.accept');
        Route::delete('consent', 'withdrawConsent')->name('consent.withdraw');
        Route::post('tracker-code', 'trackerCode')->middleware('throttle:10,60,field.tracker-code')->name('tracker-code');
        Route::post('shift', 'startShift')->name('shift.start');
        Route::delete('shift', 'endShift')->name('shift.end');
        Route::post('locations', 'locations')->middleware('throttle:locations')->name('locations');
        Route::post('activities', 'storeActivity')->middleware('throttle:60,1,activities.store')->name('activities.store');
        Route::post('members', 'registerMember')->middleware('throttle:field-register')->name('members.store');
    });
    // The same Field work page for coordinators: shifts, live location while on shift, activities, registering people.
    Route::middleware(['role:coordinator', 'password.changed'])->prefix('coordinator/field')->name('coordinator.field.')->controller(FieldWorkController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('consent', 'acceptConsent')->name('consent.accept');
        Route::delete('consent', 'withdrawConsent')->name('consent.withdraw');
        Route::post('tracker-code', 'trackerCode')->middleware('throttle:10,60,field.tracker-code')->name('tracker-code');
        Route::post('shift', 'startShift')->name('shift.start');
        Route::delete('shift', 'endShift')->name('shift.end');
        Route::post('locations', 'locations')->middleware('throttle:locations')->name('locations');
        Route::post('activities', 'storeActivity')->middleware('throttle:60,1,activities.store')->name('activities.store');
        Route::post('members', 'registerMember')->middleware('throttle:field-register')->name('members.store');
    });
    Route::post('coordinator/pin', [DashboardController::class, 'pin'])->middleware(['role:coordinator', 'throttle:20,1,coordinator.pin'])->name('coordinator.pin');
    Route::get('field/activities/{activity}/photo', [FieldWorkController::class, 'photo'])->name('field.activities.photo');

    // Pages coordinators and super admins share. Every query is scoped to the viewer.
    // 'site.state': on a single-state site, super admins see only that state on these pages.
    $staffRoutes = function () {
        Route::get('members', [MemberController::class, 'index'])->middleware('site.state')->name('members.index');
        Route::get('members/map', [MemberMapController::class, 'index'])->middleware('site.state')->name('members.map');
        Route::get('members/map/pins', [MemberMapController::class, 'pins'])->middleware('throttle:30,1,members.map.pins')->middleware('site.state')->name('members.map.pins');
        Route::get('leaderboard', [LeaderboardController::class, 'index'])->name('leaderboard');
        Route::get('calendar', [CalendarController::class, 'index'])->name('calendar');
        Route::get('members/export', [MemberController::class, 'export'])->middleware('throttle:10,1,members.export')->middleware('site.state')->name('members.export');
        Route::get('members/{member}', [MemberController::class, 'show'])->name('members.show');
        Route::get('canvassers', [CanvasserController::class, 'index'])->middleware('site.state')->name('canvassers.index');
        Route::post('canvassers/{member}', [CanvasserController::class, 'decide'])->name('canvassers.decide');
        Route::get('empowerment', [EmpowermentController::class, 'index'])->middleware('feature:empowerment')->name('empowerment.index');
        Route::get('posts', [PostController::class, 'index'])->name('posts.index');
        Route::post('posts/events', [PostController::class, 'storeEvent'])->name('events.store');
        Route::put('posts/events/{event}', [PostController::class, 'updateEvent'])->name('events.update');
        Route::put('posts/news/{news}', [PostController::class, 'updateNews'])->name('news.update');
        Route::delete('posts/news/{news}/photos/{photo}', [PostController::class, 'destroyPhoto'])->name('news.photos.destroy');
        Route::get('map/lgas', [MapController::class, 'lgas'])->name('map.lgas');
        Route::get('live', [LiveMapController::class, 'index'])->middleware('site.state')->name('live');
        Route::get('live/feed', [LiveMapController::class, 'feed'])->middleware('site.state')->name('live.feed');
        Route::get('live/{member}/trail', [LiveMapController::class, 'trail'])->name('live.trail');
        Route::delete('posts/events/{event}', [PostController::class, 'destroyEvent'])->name('events.destroy');
        Route::post('posts/news', [PostController::class, 'storeNews'])->name('news.store');
        Route::get('team', [TeamController::class, 'index'])->middleware('site.state')->name('team.index');
        Route::post('team', [TeamController::class, 'store'])->middleware('site.state')->name('team.store');
        Route::get('team/lookup', [TeamController::class, 'lookup'])->middleware('throttle:60,1,team.lookup')->name('team.lookup');
        Route::post('team/promote', [TeamController::class, 'promote'])->middleware('site.state')->name('team.promote');
        Route::patch('team/{person}', [TeamController::class, 'update'])->name('team.update');
        Route::post('team/{person}/password', [TeamController::class, 'resetPassword'])->name('team.password');
        Route::delete('posts/news/{news}', [PostController::class, 'destroyNews'])->name('news.destroy');
    };

    // The election command centre: super admins (whole site) and state coordinators (their state).
    $commandRoutes = function () {
        Route::get('command', [CommandCentreController::class, 'index'])->name('command');
        Route::get('command/call-centre', [CommandCentreController::class, 'callCentre'])->name('command.call-centre');
        Route::get('command/feed', [CommandCentreController::class, 'feed'])->middleware('throttle:30,1,command.feed')->name('command.feed');
        Route::get('command/contacts', [CommandCentreController::class, 'contacts'])->middleware('throttle:60,1,command.contacts')->name('command.contacts');
        Route::get('command/geo', [CommandCentreController::class, 'geo'])->name('command.geo');
        Route::get('command/live', [CommandCentreController::class, 'live'])->middleware('throttle:60,1,command.live')->name('command.live');
        Route::get('command/team', [CommandCentreController::class, 'team'])->middleware('throttle:30,1,command.team')->name('command.team');
        Route::get('command/people/{person}', [PersonReportController::class, 'show'])->middleware('throttle:60,1,command.people.show')->name('command.people.show');
        Route::get('people/{person}', [PersonReportController::class, 'page'])->name('people.report');
        Route::get('command/people/{person}/trail', [PersonReportController::class, 'trail'])->middleware('throttle:60,1,command.people.trail')->name('command.people.trail');
        Route::get('command/area/{id}', [CommandCentreController::class, 'area'])->whereNumber('id')->middleware('throttle:60,1,command.area')->name('command.area');
        Route::get('command/news', [CommandCentreController::class, 'news'])->middleware('throttle:30,1,command.news')->name('command.news');
        Route::get('command/incidents', [IncidentDeskController::class, 'index'])->middleware('throttle:120,1,command.incidents')->name('command.incidents');
        Route::get('command/incidents/{incident}', [IncidentDeskController::class, 'show'])->name('command.incidents.show');
        Route::patch('command/incidents/{incident}', [IncidentDeskController::class, 'update'])->name('command.incidents.update');
        Route::get('command/calls', [PhoneLineController::class, 'index'])->middleware('throttle:120,1,command.calls')->name('command.calls');
        Route::post('command/calls', [PhoneLineController::class, 'store'])->middleware('throttle:30,1,command.calls.store')->name('command.calls.store');
        Route::post('command/calls/token', [PhoneLineController::class, 'token'])->middleware('throttle:20,1,command.calls.token')->name('command.calls.token');
        Route::post('command/calls/presence', [PhoneLineController::class, 'presence'])->middleware('throttle:20,1,command.calls.presence')->name('command.calls.presence');
        Route::post('command/calls/direct', [PhoneLineController::class, 'direct'])->middleware('throttle:60,1,command.calls.direct')->name('command.calls.direct');
        Route::post('command/calls/incoming', [PhoneLineController::class, 'incoming'])->middleware('throttle:60,1,command.calls.incoming')->name('command.calls.incoming');
        Route::patch('command/calls/{call}/outcome', [PhoneLineController::class, 'outcome'])->name('command.calls.outcome');
        Route::get('command/calls/map', [PhoneLineController::class, 'map'])->middleware('throttle:30,1,command.calls.map')->name('command.calls.map');
        Route::patch('command/calls/{call}/feedback', [PhoneLineController::class, 'feedback'])->middleware('throttle:60,1,command.calls.feedback')->name('command.calls.feedback');
        Route::patch('command/calls/{call}/handled', [PhoneLineController::class, 'handled'])->name('command.calls.handled');
    };

    Route::middleware(['role:coordinator', 'password.changed'])->prefix('coordinator')->name('coordinator.')->group(function () use ($staffRoutes, $commandRoutes) {
        Route::get('/', [DashboardController::class, 'coordinator'])->name('dashboard');
        $staffRoutes();
        Route::middleware('state.coordinator')->group($commandRoutes);
    });

    Route::middleware(['role:super_admin', 'password.changed'])->prefix('admin')->name('admin.')->group(function () use ($staffRoutes, $commandRoutes) {
        Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');
        Route::get('states/{state}', [DashboardController::class, 'state'])->name('states.show');
        Route::get('coordinators', [CoordinatorController::class, 'index'])->name('coordinators.index');
        Route::post('coordinators', [CoordinatorController::class, 'store'])->name('coordinators.store');
        Route::patch('coordinators/{coordinator}', [CoordinatorController::class, 'update'])->name('coordinators.update');
        $commandRoutes();
        Route::get('admins', [AdminController::class, 'index'])->name('admins.index');
        Route::post('admins', [AdminController::class, 'store'])->name('admins.store');
        Route::patch('admins/{admin}', [AdminController::class, 'update'])->name('admins.update');
        Route::get('settings', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::resource('slides', SlideController::class)->except('show');
        Route::patch('slides/{slide}/toggle', [SlideController::class, 'toggle'])->name('slides.toggle');
        Route::get('x-posts', [XPostController::class, 'index'])->name('x-posts.index');
        Route::post('x-posts', [XPostController::class, 'store'])->name('x-posts.store');
        Route::delete('x-posts/{xPost}', [XPostController::class, 'destroy'])->name('x-posts.destroy');
        $staffRoutes();
    });
});
