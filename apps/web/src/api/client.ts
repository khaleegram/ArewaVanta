import type { RegistrationData, RegistrationTeam } from "../registrationTypes";
import type { ChatAnswerEvent, ChatCard, ChatSummary, ChatThread } from "../chatTypes";
import type { IntakeBoard, IntakeDraft, IntakeImpact, IntakeMemory, IntakeOp, IntakePublishResult } from "../intakeTypes";
import type { AssistantThread, AssistantThreadSummary, AssistantMessageInput, AssistantProposalEdit } from "../assistantTypes";
import type {
  AccountTeam,
  AccountTeamDetail,
  AnalyticsDashboard,
  ApiData,
  ApiPage,
  AuthSession,
  CaptainSquadSubmissions,
  CompetitionTemplate,
  CompetitionSlots,
  SlotAssignment,
  CreateEventInput,
  EventStandings,
  EventSubmissionReview,
  EventSummary,
  Id,
  ManageEvent,
  RecurrenceAction,
  ManageEventSummary,
  ManageClan,
  ClanEditResponse,
  ClanPlayer,
  EventCheckIn,
  CompetitionOrganizerTeam,
  ClanMonthlyReport,
  MatchParticipant,
  ManageSquad,
  ManagePlayer,
  RosterMember,
  ManagePerson,
  MatchResultInput,
  PlayerProfile,
  PlayerRanking,
  PublicEvent,
  PublicClan,
  PublicTeam,
  PublicLobby,
  RoomItem,
  PublicSquad,
  PublicPlayer,
  PublicMatchResult,
  ScoringPreset,
  ScheduleInput,
  ScreenshotImport,
  ResultSheet,
  SavedResult,
  SeasonStandings,
  SeriesStandings,
  SquadHistoryEntry,
  User,
} from "./types";

const base = (import.meta.env.VITE_API_BASE_URL?.trim() || "/api/v1").replace(
  /\/+$/,
  "",
);
type Options = {
  token?: string;
  signal?: AbortSignal;
  query?: Record<string, string | number | undefined>;
  body?: unknown;
  method?: "GET" | "POST" | "PUT" | "PATCH" | "DELETE";
};
export class ApiError extends Error {
  constructor(
    public readonly status: number,
    message: string,
    public readonly errors: Record<string, string[]> = {},
  ) {
    super(message);
    this.name = "ApiError";
  }
}
function fallbackMessage(status: number) {
  if (status === 401) return "Please sign in again to continue.";
  if (status === 403) return "You don’t have permission to do that.";
  if (status === 404)
    return "That item could not be found. It may have been removed.";
  if (status === 409)
    return "This changed while you were working. Reload and try again.";
  if (status === 422) return "Please check the form and try again.";
  if (status === 429)
    return "Too many attempts. Please wait a moment and try again.";
  if (status >= 500)
    return "ArewaVanta is having trouble right now. Please try again.";
  return "We couldn’t complete that request. Please try again.";
}
async function request<T>(path: string, options: Options = {}): Promise<T> {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(options.query ?? {}))
    if (value !== undefined) query.set(key, String(value));
  const headers = new Headers({ Accept: "application/json" });
  if (options.body !== undefined)
    headers.set("Content-Type", "application/json");
  if (options.token) headers.set("Authorization", `Bearer ${options.token}`);
  let response: Response;
  try {
    response = await fetch(`${base}${path}${query.size ? `?${query}` : ""}`, {
      method: options.method ?? "GET",
      cache: "no-store",
      headers,
      body:
        options.body === undefined ? undefined : JSON.stringify(options.body),
      signal: options.signal,
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === "AbortError")
      throw error;
    throw new ApiError(
      0,
      "Could not reach ArewaVanta. Check your connection and try again.",
    );
  }
  const payload: unknown =
    response.status === 204
      ? undefined
      : await response.json().catch(() => undefined);
  if (!response.ok) {
    const details =
      payload && typeof payload === "object"
        ? (payload as { message?: unknown; errors?: unknown })
        : {};
    const message =
      typeof details.message === "string"
        ? details.message
        : fallbackMessage(response.status);
    const errors =
      details.errors && typeof details.errors === "object"
        ? (details.errors as Record<string, string[]>)
        : {};
    throw new ApiError(response.status, message, errors);
  }
  if (response.status !== 204 && payload === undefined)
    throw new ApiError(
      response.status,
      "Something went wrong. Please refresh and try again.",
    );
  return payload as T;
}
async function upload<T>(
  path: string,
  token: string,
  form: FormData,
  signal?: AbortSignal,
): Promise<T> {
  let response: Response;
  try {
    response = await fetch(`${base}${path}`, {
      method: "POST",
      headers: {
        Accept: "application/json",
        Authorization: `Bearer ${token}`,
      },
      body: form,
      signal,
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === "AbortError")
      throw error;
    throw new ApiError(
      0,
      "Could not reach ArewaVanta. Check your connection and try again.",
    );
  }
  const payload: unknown =
    response.status === 204
      ? undefined
      : await response.json().catch(() => undefined);
  if (!response.ok) {
    const details =
      payload && typeof payload === "object"
        ? (payload as { message?: unknown; errors?: unknown })
        : {};
    const message =
      typeof details.message === "string"
        ? details.message
        : fallbackMessage(response.status);
    const errors =
      details.errors && typeof details.errors === "object"
        ? (details.errors as Record<string, string[]>)
        : {};
    throw new ApiError(response.status, message, errors);
  }
  if (payload === undefined)
    throw new ApiError(
      response.status,
      "Something went wrong. Please refresh and try again.",
    );
  return payload as T;
}
const key = (value: string) => encodeURIComponent(value);
export const api = {
  inviteCaptain: (token: string, clanId: string, email: string) =>
    request<{ message: string }>(
      `/manage/clans/${key(clanId)}/captain-invitations`,
      { token, method: "POST", body: { email } },
    ),
  inspectInvitation: (token: string, signal?: AbortSignal) =>
    request<
      ApiData<{ clan: string; email: string; existing_account: boolean }>
    >("/captain-invitations/inspect", {
      method: "POST",
      body: { token },
      signal,
    }),
  acceptInvitation: (
    token: string,
    name: string | undefined,
    password: string,
    password_confirmation: string | undefined,
  ) =>
    request<ApiData<{ token: string }>>("/captain-invitations/accept", {
      method: "POST",
      body: { token, name, password, password_confirmation },
    }),
  inviteCompetitionOrganizer: (token: string, eventId: string, email: string) =>
    request<{ message: string }>(
      `/manage/events/${key(eventId)}/organizer-invitations`,
      { token, method: "POST", body: { email } },
    ),
  inspectCompetitionOrganizerInvitation: (
    token: string,
    signal?: AbortSignal,
  ) =>
    request<
      ApiData<{
        event_id: string;
        competition: string;
        email: string;
        existing_account: boolean;
      }>
    >("/competition-organizer-invitations/inspect", {
      method: "POST",
      body: { token },
      signal,
    }),
  acceptCompetitionOrganizerInvitation: (
    token: string,
    name: string | undefined,
    password: string,
    password_confirmation: string | undefined,
  ) =>
    request<ApiData<{ token: string }>>(
      "/competition-organizer-invitations/accept",
      {
        method: "POST",
        body: { token, name, password, password_confirmation },
      },
    ),
  activity: (token: string, signal?: AbortSignal) =>
    request<
      ApiData<{
        items: {
          id: number;
          message: string;
          read_at: string | null;
          created_at: string;
        }[];
        unread: number;
        push_public_key: string | null;
      }>
    >("/manage/activity", { token, signal }),
  markActivityRead: (token: string) =>
    request<void>("/manage/activity/read", { token, method: "POST" }),
  pushConfig: (signal?: AbortSignal) =>
    request<ApiData<{ public_key: string | null }>>("/push/config", { signal }),
  pushSubscribe: (body: unknown, token?: string | null) =>
    request<ApiData<{ subscribed: boolean }>>("/push/subscriptions", { method: "POST", body, ...(token ? { token } : {}) }),
  pushUnsubscribe: (endpoint: string) =>
    request<void>("/push/subscriptions", { method: "DELETE", body: { endpoint } }),
  analytics: (token: string, days: number, signal?: AbortSignal) =>
    request<ApiData<AnalyticsDashboard>>("/manage/analytics", { token, query: { days }, signal }),
  rooms: (token: string, signal?: AbortSignal) =>
    request<ApiData<RoomItem[]>>("/manage/rooms", { token, signal }),
  roomSave: (token: string, dayId: string, body: { code: string; password: string; note: string; notify: boolean; every_captain: boolean }) =>
    request<ApiData<{ code: string; sent: { captains: number; others: number; captain_devices: number; other_devices: number } | null }>>(`/manage/rooms/days/${key(dayId)}`, { token, method: "PUT", body }),
  roomDelete: (token: string, dayId: string) =>
    request<void>(`/manage/rooms/days/${key(dayId)}`, { token, method: "DELETE" }),
  subscribePush: (token: string, body: unknown) =>
    request<{ message: string }>("/manage/push-subscriptions", {
      token,
      method: "POST",
      body,
    }),
  unsubscribePush: (token: string, endpoint: string) =>
    request<void>("/manage/push-subscriptions", {
      token,
      method: "DELETE",
      body: { endpoint },
    }),
  addNewRosterPlayer: (
    token: string,
    squadId: string,
    current_ign: string,
    uid: string | null,
  ) =>
    request<ApiData<RosterMember>>(`/manage/squads/${key(squadId)}/roster`, {
      token,
      method: "POST",
      body: { current_ign, uid },
    }),
  managePeople: (token: string, page = 1, search = "", signal?: AbortSignal, clanId?: string) =>
    request<ApiPage<ManagePerson>>("/manage/people", {
      token,
      signal,
      query: { page, search, clan_id: clanId },
    }),
  assignCaptain: (token: string, userId: string | number, clanId: string) =>
    request<ApiData<{ id: Id }>>(
      `/manage/people/${key(String(userId))}/roles`,
      {
        token,
        method: "POST",
        body: { role: "clan_captain", scope_type: "clan", scope_id: clanId },
      },
    ),
  assignCompetitionOrganizer: (
    token: string,
    userId: string | number,
    eventId: string,
  ) =>
    request<ApiData<{ id: Id }>>(
      `/manage/people/${key(String(userId))}/roles`,
      {
        token,
        method: "POST",
        body: { role: "organizer", scope_type: "event", scope_id: eventId },
      },
    ),
  revokeCaptain: (token: string, userId: string | number, roleId: string) =>
    request<void>(
      `/manage/people/${key(String(userId))}/roles/${key(roleId)}`,
      { token, method: "DELETE" },
    ),
  manageClans: (token: string, page = 1, signal?: AbortSignal) =>
    request<ApiPage<ManageClan>>("/manage/clans", {
      token,
      query: { page },
      signal,
    }),
  createClan: (
    token: string,
    body: { name: string; tag: string; bio: string | null },
  ) =>
    request<ApiData<ClanEditResponse>>("/manage/clans", {
      method: "POST",
      token,
      body,
    }),
  updateClan: (
    token: string,
    id: string,
    body: { name: string; tag: string; bio: string | null },
  ) =>
    request<ApiData<ClanEditResponse>>(`/manage/clans/${key(id)}`, {
      method: "PATCH",
      token,
      body,
    }),
  renameSquad: (token: string, squadId: string, name: string) =>
    request<ApiData<ManageSquad>>(`/manage/squads/${key(squadId)}`, { method: "PATCH", token, body: { name } }),
  createSquad: (token: string, clanId: string, body: { name?: string; tag?: string | null }) =>
    request<ApiData<ManageSquad>>(`/manage/clans/${key(clanId)}/squads`, {
      method: "POST",
      token,
      body,
    }),
  roster: (token: string, squadId: string, signal?: AbortSignal) =>
    request<ApiData<RosterMember[]>>(`/manage/squads/${key(squadId)}/roster`, {
      token,
      signal,
    }),
  addRosterPlayer: (
    token: string,
    squadId: string,
    playerId: string,
    moveFromSquadId?: string,
  ) =>
    request<ApiData<Omit<RosterMember, "joined_at">>>(
      `/manage/squads/${key(squadId)}/roster`,
      {
        method: "POST",
        token,
        body: {
          player_id: playerId,
          ...(moveFromSquadId ? { move_from_squad_id: moveFromSquadId } : {}),
        },
      },
    ),
  removeRosterPlayer: (token: string, squadId: string, playerId: string) =>
    request<void>(`/manage/squads/${key(squadId)}/roster/${key(playerId)}`, {
      method: "DELETE",
      token,
    }),
  squadEventSubmissions: (
    token: string,
    squadId: string,
    signal?: AbortSignal,
  ) =>
    request<ApiData<CaptainSquadSubmissions>>(
      `/manage/squads/${key(squadId)}/event-submissions`,
      { token, signal },
    ),
  submitSquadForEvent: (token: string, squadId: string, eventId: string) =>
    request<ApiData<{ id: Id; event_id: Id; squad_id: Id; status: string }>>(
      `/manage/squads/${key(squadId)}/event-submissions`,
      { token, method: "POST", body: { event_id: eventId } },
    ),
  withdrawSquadSubmission: (
    token: string,
    squadId: string,
    submissionId: string,
  ) =>
    request<void>(
      `/manage/squads/${key(squadId)}/event-submissions/${key(submissionId)}`,
      { token, method: "DELETE" },
    ),
  managePlayer: (token: string, id: string) =>
    request<ApiData<ManagePlayer>>(`/manage/players/${key(id)}`, { token }),
  createPlayer: (token: string, body: Omit<ManagePlayer, "id">) =>
    request<ApiData<ManagePlayer>>("/manage/players", {
      method: "POST",
      token,
      body,
    }),
  updatePlayer: (token: string, id: string, body: Omit<ManagePlayer, "id">) =>
    request<ApiData<ManagePlayer>>(`/manage/players/${key(id)}`, {
      method: "PATCH",
      token,
      body,
    }),
  lobby: (signal?: AbortSignal) =>
    request<ApiData<PublicLobby | null>>("/lobby", { signal }),
  teams: (page = 1, search = "", signal?: AbortSignal) =>
    request<ApiPage<PublicTeam>>("/teams", { query: { page, search }, signal }),
  clans: (page = 1, search = "", signal?: AbortSignal) =>
    request<ApiPage<PublicClan>>("/clans", { query: { page, search }, signal }),
  clan: (slug: string, signal?: AbortSignal) =>
    request<ApiData<PublicClan>>(`/clans/${key(slug)}`, { signal }),
  squad: (slug: string, signal?: AbortSignal) =>
    request<ApiData<PublicSquad>>(`/squads/${key(slug)}`, { signal }),
  squadHistory: (slug: string, signal?: AbortSignal) =>
    request<ApiData<SquadHistoryEntry[]>>(`/squads/${key(slug)}/history`, {
      signal,
    }),
  players: (page = 1, search = "", signal?: AbortSignal) =>
    request<ApiPage<PublicPlayer>>("/players", {
      query: { page, search },
      signal,
    }),
  events: (page = 1, signal?: AbortSignal) =>
    request<ApiPage<EventSummary>>("/events", {
      query: { page, per_page: 50 },
      signal,
    }),
  event: (slug: string, signal?: AbortSignal) =>
    request<ApiData<PublicEvent>>(`/events/${key(slug)}`, { signal }),
  matchResults: (id: string, signal?: AbortSignal) =>
    request<ApiData<PublicMatchResult>>(`/matches/${key(id)}/results`, {
      signal,
    }),
  eventStandings: (slug: string, signal?: AbortSignal) =>
    request<ApiData<EventStandings>>(`/events/${key(slug)}/standings`, {
      signal,
    }),
  seasonStandings: (id: Id, signal?: AbortSignal) =>
    request<ApiData<SeasonStandings>>(`/seasons/${key(id)}/standings`, {
      signal,
    }),
  seriesStandings: (id: Id, signal?: AbortSignal) =>
    request<ApiData<SeriesStandings>>(`/series/${key(id)}/standings`, {
      signal,
    }),
  playerRankings: (page = 1, signal?: AbortSignal) =>
    request<ApiPage<PlayerRanking>>("/rankings/players", {
      query: { page },
      signal,
    }),
  player: (id: Id, page = 1, signal?: AbortSignal) =>
    request<ApiData<PlayerProfile>>(`/players/${key(id)}`, {
      query: { page },
      signal,
    }),
  login: (email: string, password: string, signal?: AbortSignal) =>
    request<ApiData<AuthSession>>("/auth/login", {
      method: "POST",
      body: { email, password, device_name: "arewavanta-web" },
      signal,
    }),
  register: (input: {
    name: string;
    email: string;
    password: string;
    password_confirmation: string;
  }, signal?: AbortSignal) =>
    request<ApiData<AuthSession>>("/auth/register", {
      method: "POST",
      body: { ...input, device_name: "arewavanta-web" },
      signal,
    }),
  sendPasswordResetLink: (email: string, signal?: AbortSignal) =>
    request<{ message: string }>("/auth/forgot-password", {
      method: "POST",
      body: { email },
      signal,
    }),
  resetPassword: (
    email: string,
    token: string,
    password: string,
    password_confirmation: string,
    signal?: AbortSignal,
  ) =>
    request<{ message: string }>("/auth/reset-password", {
      method: "POST",
      body: { email, token, password, password_confirmation },
      signal,
    }),
  me: (token: string, signal?: AbortSignal) =>
    request<ApiData<User>>("/auth/me", { token, signal }),
  logout: (token: string, signal?: AbortSignal) =>
    request<void>("/auth/logout", { method: "POST", token, signal }),
  manageEvents: (token: string, page = 1, signal?: AbortSignal) =>
    request<ApiPage<ManageEventSummary>>("/manage/events", {
      token,
      query: { page },
      signal,
    }),
  manageEvent: (token: string, id: Id, signal?: AbortSignal) =>
    request<ApiData<ManageEvent>>(`/manage/events/${key(id)}`, {
      token,
      signal,
    }),
  updateRecurrence: (
    token: string,
    eventId: Id,
    action: RecurrenceAction,
    reason?: string,
  ) =>
    request<ApiData<ManageEvent>>(`/manage/events/${key(eventId)}/recurrence`, {
      token,
      method: "PATCH",
      body: { action, ...(reason ? { reason } : {}) },
    }),
  scoringPresets: (token: string, signal?: AbortSignal) =>
    request<ApiData<ScoringPreset[]>>("/manage/scoring-presets", {
      token,
      signal,
    }),
  publicScoringPresets: (signal?: AbortSignal) =>
    request<ApiData<ScoringPreset[]>>("/scoring-presets", { signal }),
  updateEvent: (
    token: string,
    id: Id,
    body: Partial<CreateEventInput>,
    signal?: AbortSignal,
  ) =>
    request<ApiData<ManageEvent>>(`/manage/events/${key(id)}`, {
      method: "PATCH",
      token,
      body,
      signal,
    }),
  updateSchedule: (
    token: string,
    id: Id,
    days: ScheduleInput,
    signal?: AbortSignal,
  ) =>
    request<ApiData<ManageEvent>>(`/manage/events/${key(id)}/schedule`, {
      method: "PUT",
      token,
      body: { days },
      signal,
    }),
  templates: (token: string, signal?: AbortSignal) =>
    request<ApiData<CompetitionTemplate[]>>("/manage/competition-templates", {
      token,
      signal,
    }),
  createEvent: (token: string, body: CreateEventInput, signal?: AbortSignal) =>
    request<ApiData<ManageEvent>>("/manage/events", {
      method: "POST",
      token,
      body,
      signal,
    }),
  setEventSquads: (
    token: string,
    id: Id,
    squadIds: Id[],
    signal?: AbortSignal,
  ) =>
    request<ApiData<ManageEvent>>(`/manage/events/${key(id)}/squads`, {
      method: "PUT",
      token,
      body: { squad_ids: squadIds },
      signal,
    }),
  competitionSlots: (token: string, eventId: Id, signal?: AbortSignal) =>
    request<ApiData<CompetitionSlots>>(`/manage/events/${key(eventId)}/slots`, { token, signal }),
  saveCompetitionSlots: (token: string, eventId: Id, slots: SlotAssignment[], expectedVersion: string) =>
    request<ApiData<CompetitionSlots>>(`/manage/events/${key(eventId)}/slots`, { token, method: "PUT", body: { slots, expected_version: expectedVersion } }),
  eventSubmissions: (token: string, eventId: Id, signal?: AbortSignal) =>
    request<ApiData<EventSubmissionReview>>(
      `/manage/events/${key(eventId)}/submissions`,
      { token, signal },
    ),
  decideEventSubmission: (
    token: string,
    eventId: Id,
    submissionId: Id,
    decision: "select" | "not_selected" | "pending",
    slotNumber?: number,
  ) =>
    request<
      ApiData<{
        id: Id;
        event_id: Id;
        squad_id: Id;
        status: string;
        slot_number: number | null;
      }>
    >(`/manage/events/${key(eventId)}/submissions/${key(submissionId)}`, {
      token,
      method: "PATCH",
      body: {
        decision,
        ...(slotNumber === undefined ? {} : { slot_number: slotNumber }),
      },
    }),
  competitionOrganizers: (
    token: string,
    eventId: string,
    signal?: AbortSignal,
  ) =>
    request<ApiData<CompetitionOrganizerTeam>>(
      `/manage/events/${key(eventId)}/organizers`,
      { token, signal },
    ),
  eventCheckIn: (token: string, id: Id, signal?: AbortSignal) =>
    request<ApiData<EventCheckIn>>(`/manage/events/${key(id)}/check-in`, {
      token,
      signal,
    }),
  clanMonthlyReport: (
    token: string,
    clanId: Id,
    month: string,
    signal?: AbortSignal,
  ) =>
    request<ApiData<ClanMonthlyReport>>(
      `/manage/clans/${key(clanId)}/reports/monthly`,
      { token, query: { month }, signal },
    ),
  createClanPlayer: (
    token: string,
    clanId: string,
    currentIgn: string,
    uid: string | null,
  ) =>
    request<ApiData<ClanPlayer>>(`/manage/clans/${key(clanId)}/players`, {
      token,
      method: "POST",
      body: { current_ign: currentIgn, uid },
    }),
  updateClanPlayer: (
    token: string,
    clanId: Id,
    playerId: Id,
    body: { current_ign: string; uid?: string | null },
  ) =>
    request<ApiData<ClanPlayer>>(
      `/manage/clans/${key(clanId)}/players/${key(playerId)}`,
      { token, method: "PATCH", body },
    ),
  deleteClanPlayer: (token: string, clanId: Id, playerId: Id) =>
    request<void>(`/manage/clans/${key(clanId)}/players/${key(playerId)}`, {
      token,
      method: "DELETE",
    }),
  clanPlayers: (token: string, clanId: Id, signal?: AbortSignal) =>
    request<ApiData<ClanPlayer[]>>(`/manage/clans/${key(clanId)}/players`, {
      token,
      signal,
    }),
  matchParticipants: (
    token: string,
    matchId: Id,
    search: string,
    clanId?: Id,
    signal?: AbortSignal,
  ) =>
    request<ApiData<MatchParticipant[]> & { meta: { has_more: boolean } }>(
      `/manage/matches/${key(matchId)}/players`,
      { token, signal, query: { search, clan_id: clanId } },
    ),
  addLateEntry: (
    token: string,
    matchId: Id,
    body: { squad_id?: Id; clan_id?: Id; slot_number: number },
  ) =>
    request<ApiData<{ squad_id: Id; sheet: ResultSheet }>>(
      `/manage/matches/${key(matchId)}/late-entries`,
      { token, method: "POST", body },
    ),
  resultSheet: (token: string, matchId: Id, signal?: AbortSignal) =>
    request<ApiData<ResultSheet>>(
      `/manage/matches/${key(matchId)}/result-sheet`,
      { token, signal },
    ),
  importScreenshot: (
    token: string,
    matchId: Id,
    images: File[],
    signal?: AbortSignal,
  ) => {
    const form = new FormData();
    for (const image of images) form.append("images[]", image);
    return upload<ApiData<ScreenshotImport>>(
      `/manage/matches/${key(matchId)}/screenshot-import`,
      token,
      form,
      signal,
    );
  },
  saveResults: (
    token: string,
    matchId: Id,
    results: MatchResultInput[],
    expectedLockVersion: number | null,
    expectedScoringVersionId: Id | null,
    signal?: AbortSignal,
  ) =>
    request<ApiData<SavedResult>>(`/manage/matches/${key(matchId)}/results`, {
      method: "PUT",
      token,
      body: {
        results,
        patch_mode: true,
        expected_lock_version: expectedLockVersion,
        expected_scoring_version_id: expectedScoringVersionId,
      },
      signal,
    }),
  assistantThreads: (token: string, eventId: Id, signal?: AbortSignal) =>
    request<ApiData<AssistantThreadSummary[]>>(`/manage/events/${key(eventId)}/assistant-threads`, { token, signal }),
  createAssistantThread: (token: string, eventId: Id) =>
    request<ApiData<AssistantThread>>(`/manage/events/${key(eventId)}/assistant-threads`, { token, method: "POST" }),
  assistantThread: (token: string, threadId: Id, signal?: AbortSignal) =>
    request<ApiData<AssistantThread>>(`/manage/assistant-threads/${key(threadId)}`, { token, signal }),
  sendAssistantMessage: (token: string, threadId: Id, input: AssistantMessageInput) => {
    const form = new FormData();
    form.append("client_id", input.client_id);
    form.append("message", input.message);
    if (input.match_id) form.append("match_id", input.match_id);
    for (const file of input.images ?? []) form.append("images[]", file);
    for (const file of input.csv_files ?? []) form.append("csv_files[]", file);
    for (const id of input.recheck_evidence_ids ?? []) form.append("recheck_evidence_ids[]", id);
    return upload<ApiData<AssistantThread>>(`/manage/assistant-threads/${key(threadId)}/messages`, token, form);
  },
  managePlayerWarnings: (token: string, playerId: Id) =>
    request<ApiData<{ id: string; severity: string; reason: string; issued_at: string; revoked_at: string | null; revoked_reason: string | null }[]>>(`/manage/players/${key(playerId)}/warnings`, { token }),
  editAssistantProposal: (token: string, threadId: Id, proposalId: Id, edits: AssistantProposalEdit[]) =>
    request<ApiData<AssistantThread>>(`/manage/assistant-threads/${key(threadId)}/proposals/${key(proposalId)}/edit`, { token, method: "PATCH", body: { edits } }),
  decideAssistantProposal: (token: string, threadId: Id, proposalId: Id, decision: "accept" | "reject" | "undo") =>
    request<ApiData<AssistantThread>>(`/manage/assistant-threads/${key(threadId)}/proposals/${key(proposalId)}`, { token, method: "PATCH", body: { decision } }),
  assistantEvidence: async (token: string, threadId: Id, evidenceId: Id, signal?: AbortSignal): Promise<Blob> => {
    const response = await fetch(`${base}/manage/assistant-threads/${key(threadId)}/evidence/${key(evidenceId)}`, {
      headers: { Authorization: `Bearer ${token}`, Accept: "image/*, text/csv" }, cache: "no-store", signal,
    });
    if (!response.ok) throw new ApiError(response.status, "Could not open the saved evidence. Refresh the chat and try again.");
    return response.blob();
  },
  intakeBoard: (token: string, eventId: Id, signal?: AbortSignal) =>
    request<ApiData<IntakeBoard>>(`/manage/events/${key(eventId)}/intake`, { token, signal }),
  intakeUpload: (token: string, eventId: Id, files: File[], matchId?: string | null) => {
    const form = new FormData();
    if (matchId) form.append("match_id", matchId);
    for (const file of files) form.append("images[]", file);
    return upload<ApiData<IntakeDraft>>(`/manage/events/${key(eventId)}/intake/drafts`, token, form);
  },
  intakeDraft: (token: string, id: Id, signal?: AbortSignal) =>
    request<ApiData<IntakeDraft>>(`/manage/intake/drafts/${key(id)}`, { token, signal }),
  intakeEdit: (token: string, id: Id, version: number, ops: IntakeOp[]) =>
    request<ApiData<IntakeDraft>>(`/manage/intake/drafts/${key(id)}`, { token, method: "PATCH", body: { version, ops } }),
  intakePublish: (token: string, id: Id) =>
    request<ApiData<{ draft: IntakeDraft; result: IntakePublishResult }>>(`/manage/intake/drafts/${key(id)}/publish`, { token, method: "POST" }),
  intakeDiscard: (token: string, id: Id) =>
    request<ApiData<IntakeDraft>>(`/manage/intake/drafts/${key(id)}`, { token, method: "DELETE" }),
  intakeUndo: (token: string, id: Id) =>
    request<ApiData<IntakeDraft>>(`/manage/intake/drafts/${key(id)}/undo`, { token, method: "POST" }),
  intakeImpact: (token: string, id: Id, signal?: AbortSignal) =>
    request<ApiData<IntakeImpact | null>>(`/manage/intake/drafts/${key(id)}/impact`, { token, signal }),
  intakeCommand: (token: string, id: Id, version: number, text: string) =>
    request<ApiData<IntakeDraft> & { reply: string; applied: number }>(`/manage/intake/drafts/${key(id)}/command`, { token, method: "POST", body: { version, text } }),
  intakeMemory: (token: string, eventId: Id, signal?: AbortSignal) =>
    request<ApiData<IntakeMemory>>(`/manage/events/${key(eventId)}/intake/memory`, { token, signal }),
  intakeForget: (token: string, eventId: Id, aliasId: Id) =>
    request<ApiData<{ deleted: boolean }>>(`/manage/events/${key(eventId)}/intake/aliases/${key(aliasId)}`, { token, method: "DELETE" }),
  intakeRule: (token: string, eventId: Id, kind: string, active: boolean) =>
    request<ApiData<{ kind: string; active: boolean }[]>>(`/manage/events/${key(eventId)}/intake/rulings`, { token, method: "PUT", body: { kind, active } }),
  publicRegistration: (signal?: AbortSignal) =>
    request<ApiData<RegistrationData>>("/registration", { signal }),
  accountTeams: (token: string, signal?: AbortSignal) =>
    request<ApiData<AccountTeam[]>>("/manage/teams", { token, signal }),
  accountTeam: (token: string, id: Id, signal?: AbortSignal) =>
    request<ApiData<AccountTeamDetail>>(`/manage/teams/${key(id)}`, { token, signal }),
  createAccountTeam: (token: string, name: string) =>
    request<ApiData<AccountTeam>>("/manage/teams", { token, method: "POST", body: { name } }),
  updateAccountTeam: (token: string, id: Id, name: string) =>
    request<ApiData<AccountTeam>>(`/manage/teams/${key(id)}`, { token, method: "PATCH", body: { name } }),
  deleteAccountTeam: (token: string, id: Id) =>
    request<ApiData<{ deleted: boolean; archived: boolean; message: string }>>(`/manage/teams/${key(id)}`, { token, method: "DELETE" }),
  registration: (token: string, signal?: AbortSignal) =>
    request<ApiData<RegistrationData>>("/manage/registration", { token, signal }),
  registrationCreateTeam: (token: string, name: string) =>
    request<ApiData<RegistrationTeam>>("/manage/registration/teams", { token, method: "POST", body: { name } }),
  registrationSave: (token: string, dayId: string, body: { squad_id: string; slot_number: number; player_ids: string[]; starter_names?: string[] }) =>
    request<ApiData<{ id: string; slot: number }>>(`/manage/registration/days/${key(dayId)}`, { token, method: "POST", body }),
  registrationCancel: (token: string, dayId: string, squadId: string) =>
    request<ApiData<{ cancelled: boolean }>>(`/manage/registration/days/${key(dayId)}/squads/${key(squadId)}`, { token, method: "DELETE" }),
  chats: (token: string, signal?: AbortSignal) =>
    request<ApiData<ChatSummary[]>>("/manage/assistant/chats", { token, signal }),
  chatCreate: (token: string, eventId?: string | null) =>
    request<ApiData<ChatThread>>("/manage/assistant/chats", { token, method: "POST", body: { event_id: eventId ?? null } }),
  chat: (token: string, id: Id, signal?: AbortSignal) =>
    request<ApiData<ChatThread>>(`/manage/assistant/chats/${key(id)}`, { token, signal }),
  chatDelete: (token: string, id: Id) =>
    request<ApiData<{ deleted: boolean }>>(`/manage/assistant/chats/${key(id)}`, { token, method: "DELETE" }),
  chatConfirm: (token: string, chatId: Id, actionId: string) =>
    request<ApiData<ChatCard>>(`/manage/assistant/chats/${key(chatId)}/actions/${key(actionId)}/confirm`, { token, method: "POST" }),
  chatSend: async (token: string, chatId: Id, text: string, eventId: string | null, onEvent: (event: ChatAnswerEvent) => void, signal?: AbortSignal): Promise<void> => {
    const response = await fetch(`${base}/manage/assistant/chats/${key(chatId)}/messages`, {
      method: "POST", signal, cache: "no-store",
      headers: { Authorization: `Bearer ${token}`, Accept: "text/event-stream", "Content-Type": "application/json" },
      body: JSON.stringify({ text, event_id: eventId }),
    });
    if (!response.ok || !response.body) {
      const body = await response.json().catch(() => null) as { message?: string } | null;
      throw new ApiError(response.status, body?.message ?? "The assistant could not answer. Try again.");
    }
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = "";
    for (;;) {
      const { value, done } = await reader.read();
      if (done) break;
      buffer += decoder.decode(value, { stream: true });
      let cut: number;
      while ((cut = buffer.indexOf("\n\n")) >= 0) {
        const line = buffer.slice(0, cut).trim();
        buffer = buffer.slice(cut + 2);
        if (line.startsWith("data:")) { try { onEvent(JSON.parse(line.slice(5)) as ChatAnswerEvent); } catch { /* ignore a broken frame */ } }
      }
    }
  },
  intakeFile: async (token: string, draftId: Id, fileId: Id, signal?: AbortSignal): Promise<Blob> => {
    const response = await fetch(`${base}/manage/intake/drafts/${key(draftId)}/files/${key(fileId)}`, { headers: { Authorization: `Bearer ${token}`, Accept: "image/*" }, cache: "no-store", signal });
    if (!response.ok) throw new ApiError(response.status, "Could not open that screenshot.");
    return response.blob();
  },
};

/** Fire-and-forget first-party page-view beacon for the super admin analytics dashboard. */
export function trackView(payload: { path: string; referrer: string | null; visitor_id: string }, token?: string | null): void {
  const headers: Record<string, string> = { "Content-Type": "application/json", Accept: "application/json" };
  if (token) headers.Authorization = `Bearer ${token}`;
  void fetch(`${base}/analytics/view`, {
    method: "POST",
    headers,
    body: JSON.stringify(payload),
    cache: "no-store",
    keepalive: true,
  }).catch(() => { /* analytics must never disrupt the page */ });
}
