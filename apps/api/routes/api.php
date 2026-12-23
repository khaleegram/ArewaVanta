<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CaptainInvitationController;
use App\Http\Controllers\Api\V1\Manage\AdminActivityController;
use App\Http\Controllers\Api\V1\Manage\AnalyticsController;
use App\Http\Controllers\Api\V1\Manage\AssistantProposalController;
use App\Http\Controllers\Api\V1\Manage\AuditController;
use App\Http\Controllers\Api\V1\Manage\ClanMonthlyReportController;
use App\Http\Controllers\Api\V1\Manage\ClanPlayerController;
use App\Http\Controllers\Api\V1\Manage\CompetitionEventController;
use App\Http\Controllers\Api\V1\Manage\CompetitionOrganizerController;
use App\Http\Controllers\Api\V1\Manage\CompetitionOrganizerInvitationController;
use App\Http\Controllers\Api\V1\Manage\CompetitionSlotsController;
use App\Http\Controllers\Api\V1\Manage\CompetitionSquadsController;
use App\Http\Controllers\Api\V1\Manage\CompetitionTemplateController;
use App\Http\Controllers\Api\V1\Manage\DayRegistrationController;
use App\Http\Controllers\Api\V1\Manage\DirectoryController;
use App\Http\Controllers\Api\V1\Manage\EventExportController;
use App\Http\Controllers\Api\V1\Manage\EventQueriesController;
use App\Http\Controllers\Api\V1\Manage\EventRecurrenceController;
use App\Http\Controllers\Api\V1\Manage\EventScheduleController;
use App\Http\Controllers\Api\V1\Manage\EventSquadSubmissionController;
use App\Http\Controllers\Api\V1\Manage\IntakeController;
use App\Http\Controllers\Api\V1\Manage\InvestigatorController;
use App\Http\Controllers\Api\V1\Manage\MatchLateEntryController;
use App\Http\Controllers\Api\V1\Manage\MatchParticipantController;
use App\Http\Controllers\Api\V1\Manage\MatchResultController;
use App\Http\Controllers\Api\V1\Manage\MatchResultSheetController;
use App\Http\Controllers\Api\V1\Manage\MatchScoringController;
use App\Http\Controllers\Api\V1\Manage\MatchScreenshotImportController;
use App\Http\Controllers\Api\V1\Manage\OrganizationController;
use App\Http\Controllers\Api\V1\Manage\OrganizerAssistantController;
use App\Http\Controllers\Api\V1\Manage\PeopleController;
use App\Http\Controllers\Api\V1\Manage\PlayerWarningController;
use App\Http\Controllers\Api\V1\Manage\RoomController;
use App\Http\Controllers\Api\V1\Manage\ScoringPresetController as ManageScoringPresetController;
use App\Http\Controllers\Api\V1\Manage\SeasonController;
use App\Http\Controllers\Api\V1\Manage\StoreCompetitionTemplateController;
use App\Http\Controllers\Api\V1\Manage\TeamController;
use App\Http\Controllers\Api\V1\Manage\UpdateEventController;
use App\Http\Controllers\Api\V1\PasswordRecoveryController;
use App\Http\Controllers\Api\V1\Public\DayRegistrationController as PublicDayRegistrationController;
use App\Http\Controllers\Api\V1\Public\EventController as PublicEventController;
use App\Http\Controllers\Api\V1\Public\EventStandingsController;
use App\Http\Controllers\Api\V1\Public\LobbyController;
use App\Http\Controllers\Api\V1\Public\MatchResultsController;
use App\Http\Controllers\Api\V1\Public\OrganizationController as PublicOrganizationController;
use App\Http\Controllers\Api\V1\Public\PlayerController;
use App\Http\Controllers\Api\V1\Public\PlayerRankingsController;
use App\Http\Controllers\Api\V1\Public\PushSubscriptionController;
use App\Http\Controllers\Api\V1\Public\ScoringPresetController;
use App\Http\Controllers\Api\V1\Public\SeasonStandingsController;
use App\Http\Controllers\Api\V1\Public\SeriesStandingsController;
use App\Http\Controllers\Api\V1\Public\SquadHistoryController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/auth/register', [AuthController::class, 'register'])
        ->middleware('throttle:5,1')
        ->name('api.v1.auth.register');
    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1')
        ->name('api.v1.auth.login');
    Route::post('/auth/forgot-password', [PasswordRecoveryController::class, 'sendLink'])
        ->middleware('throttle:5,1')
        ->name('api.v1.auth.password.email');
    Route::post('/auth/reset-password', [PasswordRecoveryController::class, 'reset'])
        ->middleware('throttle:10,1')
        ->name('api.v1.auth.password.reset');
    Route::post('/captain-invitations/inspect', [CaptainInvitationController::class, 'inspect'])->middleware('throttle:30,1');
    Route::post('/captain-invitations/accept', [CaptainInvitationController::class, 'accept'])->middleware('throttle:5,1');
    Route::post('/competition-organizer-invitations/inspect', [CompetitionOrganizerInvitationController::class, 'inspect'])->middleware('throttle:30,1');
    Route::post('/competition-organizer-invitations/accept', [CompetitionOrganizerInvitationController::class, 'accept'])->middleware('throttle:5,1');
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
        Route::get('/auth/me', [AuthController::class, 'me'])->name('api.v1.auth.me');
    });

    Route::middleware('throttle:public-read')->group(function (): void {
        Route::get('/scoring-presets', ScoringPresetController::class)
            ->name('api.v1.scoring-presets.index');
        Route::get('/events', [PublicEventController::class, 'index'])
            ->name('api.v1.events.index');
        Route::get('/events/{event}', [PublicEventController::class, 'show'])
            ->name('api.v1.events.show');
        Route::get('/events/{event}/standings', EventStandingsController::class)
            ->name('api.v1.events.standings');
        Route::get('/matches/{match}/results', MatchResultsController::class)
            ->name('api.v1.matches.results');
        Route::get('/matches/{match}/standings', [MatchResultsController::class, 'standings'])->name('api.v1.matches.standings');
        Route::get('/clans/{clan}', [PublicOrganizationController::class, 'clan'])->name('api.v1.clans.show');
        Route::get('/squads/{squad}/history', SquadHistoryController::class)->name('api.v1.squads.history');
        Route::get('/squads/{squad}', [PublicOrganizationController::class, 'squad'])->name('api.v1.squads.show');
        Route::get('/players/{player}', [PlayerController::class, 'show'])
            ->name('api.v1.players.show');
        Route::get('/rankings/players', PlayerRankingsController::class)->name('api.v1.players.rankings');
        Route::get('/seasons/{season}/standings', SeasonStandingsController::class)->name('api.v1.seasons.standings');
        Route::get('/series/{series}/standings', SeriesStandingsController::class)->name('api.v1.series.standings');
    });
    Route::post('/analytics/view', [AnalyticsController::class, 'view'])
        ->middleware('throttle:120,1')
        ->name('api.v1.analytics.view');
    Route::get('/push/config', [PushSubscriptionController::class, 'config'])->name('api.v1.push.config');
    Route::post('/push/subscriptions', [PushSubscriptionController::class, 'subscribe'])->middleware('throttle:20,1')->name('api.v1.push.subscribe');
    Route::delete('/push/subscriptions', [PushSubscriptionController::class, 'unsubscribe'])->middleware('throttle:20,1')->name('api.v1.push.unsubscribe');
    Route::get('/lobby', LobbyController::class)
        ->middleware('throttle:public-search')
        ->name('api.v1.lobby');
    Route::get('/registration', [PublicDayRegistrationController::class, 'index'])
        ->middleware('throttle:public-read')
        ->name('api.v1.registration.index');
    Route::get('/teams', [PublicOrganizationController::class, 'teams'])
        ->middleware('throttle:public-search')
        ->name('api.v1.teams.index');
    Route::get('/clans', [PublicOrganizationController::class, 'clans'])
        ->middleware('throttle:public-search')
        ->name('api.v1.clans.index');
    Route::get('/players', [PlayerController::class, 'index'])
        ->middleware('throttle:public-search')
        ->name('api.v1.players.index');

    Route::middleware('auth:sanctum')->prefix('manage')->name('api.v1.manage.')->group(function (): void {
        Route::get('/events/{event}/intake', [IntakeController::class, 'board'])->name('intake.board');
        Route::post('/events/{event}/intake/drafts', [IntakeController::class, 'store'])->middleware('throttle:12,1')->name('intake.store');
        Route::get('/intake/drafts/{draft}', [IntakeController::class, 'show'])->name('intake.show');
        Route::patch('/intake/drafts/{draft}', [IntakeController::class, 'update'])->middleware('throttle:120,1')->name('intake.update');
        Route::post('/intake/drafts/{draft}/publish', [IntakeController::class, 'publish'])->middleware('throttle:20,1')->name('intake.publish');
        Route::delete('/intake/drafts/{draft}', [IntakeController::class, 'destroy'])->name('intake.destroy');
        Route::post('/intake/drafts/{draft}/undo', [IntakeController::class, 'undo'])->middleware('throttle:20,1')->name('intake.undo');
        Route::get('/intake/drafts/{draft}/impact', [IntakeController::class, 'impact'])->middleware('throttle:60,1')->name('intake.impact');
        Route::post('/intake/drafts/{draft}/command', [IntakeController::class, 'command'])->middleware('throttle:20,1')->name('intake.command');
        Route::get('/events/{event}/intake/memory', [IntakeController::class, 'memory'])->name('intake.memory');
        Route::delete('/events/{event}/intake/aliases/{alias}', [IntakeController::class, 'forget'])->name('intake.aliases.destroy');
        Route::put('/events/{event}/intake/rulings', [IntakeController::class, 'rule'])->name('intake.rulings');
        Route::get('/rooms', [RoomController::class, 'index'])->name('rooms.index');
        Route::put('/rooms/days/{day}', [RoomController::class, 'update'])->middleware('throttle:20,1')->name('rooms.update');
        Route::delete('/rooms/days/{day}', [RoomController::class, 'destroy'])->name('rooms.destroy');
        Route::get('/registration', [DayRegistrationController::class, 'index'])->name('registration.index');
        Route::post('/registration/teams', [DayRegistrationController::class, 'createTeam'])->middleware('throttle:10,1')->name('registration.teams.store');
        Route::get('/teams', [TeamController::class, 'index'])->name('teams.index');
        Route::post('/teams', [TeamController::class, 'store'])->middleware('throttle:10,1')->name('teams.store');
        Route::get('/teams/{squad}', [TeamController::class, 'show'])->name('teams.show');
        Route::patch('/teams/{squad}', [TeamController::class, 'update'])->name('teams.update');
        Route::delete('/teams/{squad}', [TeamController::class, 'destroy'])->name('teams.destroy');
        Route::post('/registration/days/{day}', [DayRegistrationController::class, 'store'])->middleware('throttle:60,1')->name('registration.store');
        Route::delete('/registration/days/{day}/squads/{squad}', [DayRegistrationController::class, 'destroy'])->name('registration.destroy');
        Route::put('/registration/days/{day}/closing', [DayRegistrationController::class, 'closing'])->name('registration.closing');
        Route::get('/assistant/chats', [InvestigatorController::class, 'index'])->name('assistant.chats');
        Route::post('/assistant/chats', [InvestigatorController::class, 'store'])->name('assistant.chats.store');
        Route::get('/assistant/chats/{chat}', [InvestigatorController::class, 'show'])->name('assistant.chats.show');
        Route::delete('/assistant/chats/{chat}', [InvestigatorController::class, 'destroy'])->name('assistant.chats.destroy');
        Route::post('/assistant/chats/{chat}/messages', [InvestigatorController::class, 'send'])->middleware('throttle:30,1')->name('assistant.chats.send');
        Route::post('/assistant/chats/{chat}/actions/{action}/confirm', [InvestigatorController::class, 'confirm'])->middleware('throttle:20,1')->name('assistant.chats.confirm');
        Route::get('/intake/drafts/{draft}/files/{file}', [IntakeController::class, 'file'])->name('intake.file');
        Route::get('/events/{event}/assistant-threads', [OrganizerAssistantController::class, 'index'])->name('assistant.index');
        Route::post('/events/{event}/assistant-threads', [OrganizerAssistantController::class, 'store'])->middleware('throttle:12,1')->name('assistant.store');
        Route::get('/assistant-threads/{thread}', [OrganizerAssistantController::class, 'show'])->name('assistant.show');
        Route::post('/assistant-threads/{thread}/messages', [OrganizerAssistantController::class, 'message'])->middleware('throttle:6,1')->name('assistant.messages.store');
        Route::get('/assistant-threads/{thread}/evidence/{evidence}', [OrganizerAssistantController::class, 'evidence'])->name('assistant.evidence.show');
        Route::patch('/assistant-threads/{thread}/proposals/{proposal}', [AssistantProposalController::class, 'update'])->middleware('throttle:30,1')->name('assistant.proposals.update');
        Route::get('/players/{player}/warnings', PlayerWarningController::class)->name('players.warnings.index');
        Route::patch('/assistant-threads/{thread}/proposals/{proposal}/edit', [AssistantProposalController::class, 'edit'])->middleware('throttle:60,1')->name('assistant.proposals.edit');
        Route::get('/activity', [AdminActivityController::class, 'index']);
        Route::post('/activity/read', [AdminActivityController::class, 'read']);
        Route::post('/push-subscriptions', [AdminActivityController::class, 'subscribe']);
        Route::delete('/push-subscriptions', [AdminActivityController::class, 'unsubscribe']);
        Route::get('/people', [PeopleController::class, 'index'])->name('people.index');
        Route::get('/seasons', [SeasonController::class, 'index'])->name('seasons.index');
        Route::post('/seasons', [SeasonController::class, 'store'])->name('seasons.store');
        Route::get('/seasons/{season}/standings', [SeasonController::class, 'standings'])->name('seasons.standings');
        Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics.index');
        Route::get('/audit-logs', [AuditController::class, 'index'])->name('audit-logs.index');
        Route::post('/people/{user}/roles', [PeopleController::class, 'assign'])->name('people.roles.store');
        Route::delete('/people/{user}/roles/{assignment}', [PeopleController::class, 'revoke'])->name('people.roles.destroy');
        Route::get('/clans', [OrganizationController::class, 'index'])->name('clans.index');
        Route::get('/clans/{clan}/players', [ClanPlayerController::class, 'index'])->name('clans.players.index');
        Route::post('/clans/{clan}/players', [ClanPlayerController::class, 'store'])->name('clans.players.store');
        Route::patch('/clans/{clan}/players/{player}', [ClanPlayerController::class, 'update'])->name('clans.players.update');
        Route::delete('/clans/{clan}/players/{player}', [ClanPlayerController::class, 'destroy'])->name('clans.players.destroy');
        Route::post('/clans/{clan}/captain-invitations', [CaptainInvitationController::class, 'send'])->middleware('throttle:10,1');
        Route::post('/clans', [OrganizationController::class, 'registerClan'])->name('clans.store');
        Route::patch('/clans/{clan}', [DirectoryController::class, 'updateClan'])->name('clans.update');
        Route::post('/clans/{clan}/squads', [OrganizationController::class, 'createSquad'])->name('squads.store');
        Route::patch('/squads/{squad}', [DirectoryController::class, 'updateSquad'])->name('squads.update');
        Route::put('/squads/{squad}/owner', [DirectoryController::class, 'assignOwner'])->name('squads.owner');
        Route::post('/players', [DirectoryController::class, 'storePlayer'])->name('players.store');
        Route::get('/players/{player}', [DirectoryController::class, 'showPlayer'])->name('players.show');
        Route::patch('/players/{player}', [DirectoryController::class, 'updatePlayer'])->name('players.update');
        Route::get('/squads/{squad}/roster', [OrganizationController::class, 'roster'])->name('rosters.show');
        Route::post('/squads/{squad}/roster', [OrganizationController::class, 'addRosterPlayer'])->name('rosters.store');
        Route::delete('/squads/{squad}/roster/{player}', [OrganizationController::class, 'removeRosterPlayer'])->name('rosters.destroy');
        Route::get('/squads/{squad}/event-submissions', [EventSquadSubmissionController::class, 'forSquad'])->name('squad-submissions.index');
        Route::post('/squads/{squad}/event-submissions', [EventSquadSubmissionController::class, 'storeForSquad'])->name('squad-submissions.store');
        Route::delete('/squads/{squad}/event-submissions/{submission}', [EventSquadSubmissionController::class, 'withdraw'])->name('squad-submissions.destroy');
        Route::get('/competition-templates', CompetitionTemplateController::class)
            ->name('competition-templates.index');
        Route::post('/competition-templates', StoreCompetitionTemplateController::class)
            ->name('competition-templates.store');
        Route::get('/scoring-presets', [ManageScoringPresetController::class, 'index'])->name('scoring-presets.index');
        Route::post('/scoring-presets', [ManageScoringPresetController::class, 'store'])->name('scoring-presets.store');
        Route::post('/scoring-presets/{preset}/clone', [ManageScoringPresetController::class, 'clone'])->name('scoring-presets.clone');
        Route::put('/scoring-presets/{preset}', [ManageScoringPresetController::class, 'version'])->name('scoring-presets.update');
        Route::post('/scoring-preview', [ManageScoringPresetController::class, 'preview'])->name('scoring-preview');
        Route::get('/events', [EventQueriesController::class, 'index'])
            ->name('events.index');
        Route::get('/events/{event}', [EventQueriesController::class, 'show'])
            ->name('events.show');
        Route::post('/events/{event}/organizer-invitations', [CompetitionOrganizerInvitationController::class, 'send'])->middleware('throttle:10,1')->name('events.organizer-invitations.store');
        Route::get('/events/{event}/organizers', CompetitionOrganizerController::class)->name('events.organizers.index');
        Route::get('/events/{event}/slots', [CompetitionSlotsController::class, 'show'])->name('events.slots.show');
        Route::put('/events/{event}/slots', [CompetitionSlotsController::class, 'update'])->name('events.slots.update');
        Route::get('/events/{event}/submissions', [EventSquadSubmissionController::class, 'forEvent'])->name('events.submissions.index');
        Route::patch('/events/{event}/submissions/{submission}', [EventSquadSubmissionController::class, 'decide'])->name('events.submissions.update');
        Route::get('/events/{event}/export/results', [EventExportController::class, 'results'])->name('events.export.results');
        Route::get('/events/{event}/export/standings', [EventExportController::class, 'standings'])->name('events.export.standings');
        Route::get('/events/{event}/check-in', [EventExportController::class, 'checkIn'])->name('events.check-in');
        Route::post('/events', CompetitionEventController::class)
            ->name('events.store');
        Route::patch('/events/{event}/recurrence', EventRecurrenceController::class)->name('events.recurrence.update');
        Route::patch('/events/{event}', UpdateEventController::class)
            ->name('events.update');
        Route::delete('/events/{event}', [UpdateEventController::class, 'destroy'])->name('events.destroy');
        Route::put('/events/{event}/schedule', EventScheduleController::class)->name('events.schedule.update');
        Route::put('/events/{event}/squads', [CompetitionSquadsController::class, 'event'])
            ->name('events.squads.update');
        Route::put('/matches/{match}/squads', [CompetitionSquadsController::class, 'match'])
            ->name('matches.squads.update');
        Route::get('/matches/{match}/players', MatchParticipantController::class);
        Route::get('/clans/{clan}/reports/monthly', ClanMonthlyReportController::class);
        Route::post('/matches/{match}/late-entries', MatchLateEntryController::class)->name('matches.late-entries.store');
        Route::get('/matches/{match}/result-sheet', MatchResultSheetController::class)
            ->name('matches.result-sheet.show');
        Route::post('/matches/{match}/screenshot-import', MatchScreenshotImportController::class)
            ->middleware('throttle:12,1')
            ->name('matches.screenshot-import.store');
        Route::patch('/matches/{match}/scoring', MatchScoringController::class)
            ->name('matches.scoring.update');
        Route::put('/matches/{match}/results', [MatchResultController::class, 'save'])->name('matches.results.save');
    });
});
