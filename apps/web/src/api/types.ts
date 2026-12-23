/** Public and organizer API contracts. Point values are decimal strings from the API. */
export type Id = string;
export type ApiPage<T> = {
  data: T[];
  meta: {
    current_page: number;
    last_page: number;
    total: number;
    per_page?: number;
  };
};
export type ApiData<T> = { data: T };
export type SeasonRef = { id: Id; name: string };
export type ClanRef = { id?: Id; name: string; slug?: string; tag: string | null; squad_count?: number };
export type PublicClan = {
  id: Id;
  name: string;
  slug: string;
  tag: string | null;
  bio: string | null;
  squad_count?: number;
  players?: PublicPlayer[];
  squads: { id: Id; name: string; squad_number?: number; slug: string; tag: string | null }[];
};
export type PublicTeam = { id: Id; name: string; slug: string; player_count: number };
export type PublicSquad = {
  id: Id;
  name: string;
  squad_number?: number;
  slug: string;
  tag: string | null;
  clan: { id: Id; name: string; slug: string; tag: string | null; squad_count?: number };
  roster: { id: Id; ign: string }[];
};
export type SquadHistoryEntry = {
  event: Pick<EventSummary, "id" | "title" | "slug" | "start_date" | "end_date">;
  rank: number;
  matches_played: number;
  total_kills: number;
  wins: number;
  total_points: string;
  uses_mixed_scoring_presets: boolean;
  scored_match_count: number;
};
export type PublicPlayer = { id: Id; current_ign: string };
export type ClanPlayer = PublicPlayer & { squads: { id: Id; name: string }[] };
export type EventCheckIn = {
  generated_at: string;
  event: {
    id: Id; title: string; timezone: string; squad_capacity: number; squad_size: number;
    days: { id: Id; date: string; label: string }[];
  };
  slots: {
    slot_number: number | null;
    squad: { id: Id; name: string; number: number };
    clan: { name: string; tag: string | null };
  }[];
};
export type ManageClan = {
  id: Id;
  name: string;
  slug: string;
  tag: string;
  squad_count?: number;
  squads: { id: Id; name: string; squad_number?: number; slug: string; tag: string | null }[];
};
export type ClanEditResponse = {
  id: Id;
  name: string;
  slug: string;
  tag: string;
  bio?: string | null;
};
export type ManageSquad = {
  id: Id;
  clan_id: Id;
  name: string;
  squad_number?: number;
  slug: string;
  tag: string | null;
};
export type ManagePlayer = {
  id: Id;
  clan_id?: Id | null;
  current_ign: string;
  uid: string | null;
  uid_public: boolean;
};
export type RosterMember = {
  membership_id: Id;
  player_id: Id;
  ign: string;
  joined_at: string;
};
export type AccountTeam = {
  id: string;
  name: string;
  slug: string;
  clan_id: string;
  clan: string | null;
  owned: boolean;
  status: string;
  squad_number: number | null;
  roster_count: number;
  created_at: string | null;
};
export type AccountTeamDetail = AccountTeam & {
  owner: string | null;
  roster: RosterMember[];
  pool: { id: string; ign: string }[];
  upcoming: { day_id: string; date: string; event: string | null; slot: number }[];
};
export type ManagePerson = {
  id: string | number;
  name: string;
  email: string;
  roles: { id: Id; role: string; scope_type: string; scope_id: string }[];
};
export type SquadRef = {
  id: Id;
  name: string;
  squad_number?: number;
  slug: string;
  tag: string | null;
  clan: ClanRef;
};
export type EventSummary = {
  track_player_kills?: boolean;
  series_id?: Id | null;
  skipped_at?: string | null;
  skip_reason?: string | null;
  id: Id;
  title: string;
  competition_type?: "scrim" | "league" | "tournament" | null;
  slug: string;
  timezone: string;
  season: SeasonRef | null;
  start_date: string | null;
  end_date: string | null;
  match_count: number;
  scored_match_count: number;
  squad_count?: number;
  squad_capacity?: number;
};
export type PublicMatch = {
  id: Id;
  match_index: number;
  map_code: string;
  map_label: string;
  has_results: boolean;
  is_scoring_override: boolean;
  scoring: Record<string, unknown>;
  results: PublicSquadResult[] | null;
};
export type PublicSquadResult = {
  squad_id: Id;
  squad_name: string;
  squad_number?: number | null;
  squad_slug: string | null;
  clan_name: string | null;
  clan_slug?: string | null;
  clan_tag?: string | null;
  clan_squad_count?: number | null;
  participation_status: "present" | "absent" | "unentered";
  placement: number | null;
  team_kills: number;
  total_points: string;
};
export type PublicEvent = EventSummary & {
  description?: string | null;
  maximum_position: number;
  squad_capacity: number;
  squad_size: number;
  default_scoring: { preset_name: string | null; mode: string | null };
  squads: (SquadRef & { slot_number: number | null })[];
  days: {
    id: Id;
    date: string;
    label: string;
    sort_order: number;
    matches: PublicMatch[];
  }[];
};
export type StandingMatch = {
  match_id: Id;
  event_date: string;
  match_index: number;
  map_label: string;
  scoring_preset: string;
  placement: number;
  team_kills: number;
  total_points: string;
};
export type SquadStanding = {
  rank: number;
  slot_number?: number | null;
  squad: SquadRef;
  matches_played: number;
  total_kills: number;
  wins: number;
  total_points: string;
  additive_placement_points: string;
  multiplier_scored_points: string;
  multiplier_matches: number;
  tie_break_position_sum: number | null;
  match_results: StandingMatch[];
};
export type Standings = {
  uses_mixed_scoring_presets: boolean;
  standings: SquadStanding[];
};
export type EventStandings = Standings & {
  event: { id: Id; title: string; slug: string };
};
export type SeasonStandings = Standings & {
  season: { id: Id; name: string; slug: string };
};
export type SeriesStandings = Standings & {
  series: { id: Id; title: string | null };
};
export type PlayerRanking = {
  best_game_kills?: number;
  id: Id;
  ign: string;
  appearances: number;
  total_kills: number;
  rank: number;
};
export type PlayerProfile = {
  id: Id;
  current_ign: string;
  clan?: { id: Id; name: string; slug: string; tag: string | null } | null;
  current_squads?: {
    id: Id;
    name: string;
    squad_number?: number;
    slug: string;
    clan: { name: string; slug: string; tag: string | null; squad_count?: number };
  }[];
  uid: string | null;
  appearances: number;
  total_kills: number;
  recorded_games?: number;
  unknown_scores?: number;
  kills_per_appearance: string | null;
  best_game_kills: number | null;
  match_history: {
    ign_snapshot: string;
    kills: number | null;
    match_id: Id;
    match_index: number;
    map_label: string;
    event_date: string;
    event_title: string;
    event_slug: string;
    squad_id: Id;
    squad_name_snapshot: string;
    squad_name: string;
    squad_slug: string;
    squad_number: number;
    clan_name: string;
    clan_slug?: string | null;
    clan_tag: string;
    clan_squad_count: number;
  }[];
  history_meta: { current_page: number; last_page: number; total: number };
};
export type User = {
  id: Id;
  name: string;
  email: string;
  roles: {
    role: "super_admin" | "platform_admin" | "organizer" | "clan_captain";
    scope_type: string;
    scope_id: string;
  }[];
};
export type AuthSession = { token: string; user: User };
export type CompetitionOrganizerTeam = {
  event: { id: Id; title: string; series_id: Id | null };
  members: { id: Id | number; name: string; email: string; access: "global" | "competition" }[];
  invitations: { id: number; email: string; sent_at: string; status: "pending" }[];
};
export type CompetitionTemplate = {
  id: Id;
  name: string;
  slug: string;
  description: string | null;
  timezone: string;
  squad_size: number;
  maximum_position: number;
  is_system: boolean;
  default_scoring: {
    id: Id;
    preset_name: string;
    mode: string;
    version_number: number;
  } | null;
  days: {
    label: string;
    sort_order: number;
    games: {
      game_number: number;
      map_code: string;
      map_label: string;
      rule_version_override_id: Id | null;
      override_preset_name: string | null;
    }[];
  }[];
};
export type ManageEventSummary = {
  series_id?: Id | null;
  skipped_at?: string | null;
  id: Id;
  title: string;
  slug: string;
  visibility: "public" | "private";
  season: SeasonRef | null;
  start_date: string | null;
  match_count: number;
  scored_match_count: number;
  squad_count: number;
  squad_capacity: number;
  pending_submission_count: number;
};
export type RecurrenceAction = "start" | "pause" | "resume" | "end" | "skip" | "restore";
export type ScrimRecurrence = {
  id: Id;
  state: "active" | "paused" | "ended";
  next_week_date: string | null;
  weeks: { id: Id; slug: string; start_date: string | null; end_date: string | null; skipped_at: string | null; skip_reason: string | null }[];
};
export type ManageEvent = {
  track_player_kills: boolean;
  skipped_at?: string | null;
  skip_reason?: string | null;
  recurrence?: ScrimRecurrence | null;
  id: Id;
  title: string;
  description: string | null;
  competition_type: "scrim" | "league" | "tournament" | null;
  slug: string;
  visibility: "public" | "private";
  timezone: string;
  squad_size: number;
  squad_capacity: number;
  maximum_position: number;
  season?: SeasonRef | null;
  scoring: {
    preset_name: string | null;
    version_number: number | null;
    mode: string | null;
    rules: Record<string, unknown> | null;
  };
  days?: {
    id: Id;
    date: string;
    label: string;
    sort_order: number;
    matches: {
      id: Id;
      match_index: number;
      map_code: string;
      map_label: string;
      has_results: boolean;
      is_scoring_override: boolean;
      scoring: Record<string, unknown>;
      expected_squads: {
        id: Id;
        name: string;
        squad_number?: number;
        tag: string | null;
        clan: string;
        clan_tag: string | null;
        clan_squad_count?: number;
        slot_number: number | null;
      }[];
    }[];
  }[];
  squads?: {
    id: Id;
    name: string;
    squad_number?: number;
    tag: string | null;
    clan: string;
    clan_tag: string | null;
    clan_squad_count?: number;
    slot_number: number | null;
    seed?: number | null;
  }[];
};
export type ScoringPreset = {
  id: Id;
  name: string;
  slug: string;
  description: string | null;
  is_builtin: boolean;
  versions: {
    id: Id;
    version_number: number;
    mode: string;
    kill_point_value: string;
    maximum_position: number;
  }[];
};
export type ScheduleInput = {
  id: Id | null;
  date: string;
  label: string;
  games: { id: Id | null; map_code: string; map_label: string }[];
}[];
export type CreateEventInput = {
  track_player_kills?: boolean;
  days?: ScheduleInput;
  title: string;
  description?: string | null;
  competition_type?: "scrim" | "league" | "tournament" | null;
  competition_template_id?: Id;
  season_id?: Id | null;
  scoring_rule_version_id?: Id | null;
  dates?: string[];
  timezone?: string;
  maximum_position?: number;
  squad_size?: number;
  squad_capacity?: number;
  visibility?: "public" | "private";
};
export type CaptainSquadSubmissions = {
  squad_id: Id;
  clan: { name: string; tag: string };
  opportunities: {
    id: Id;
    title: string;
    slug: string;
    series_id: Id | null;
    competition_type: "scrim" | "league" | "tournament" | null;
    start_date: string | null;
    end_date: string | null;
    squad_capacity: number;
    squad_count: number;
    status: "pending" | "selected" | "not_selected" | "withdrawn" | null;
    submission_id: Id | null;
    slot_number: number | null;
    can_submit: boolean;
    permanent?: boolean;
  }[];
  submissions: {
    id: Id;
    status: "pending" | "selected" | "not_selected" | "withdrawn";
    submitted_at: string | null;
    event: {
      id: Id;
      title: string;
      slug: string;
      start_date: string | null;
      squad_capacity: number;
    };
  }[];
};
export type EventSubmissionReview = {
  event: {
    id: Id;
    title: string;
    squad_capacity: number;
    selected_count: number;
    pending_count: number;
  };
  clans: {
    id: Id;
    name: string;
    tag: string;
    squads: {
      submission_id: Id;
      id: Id;
      name: string;
      squad_number?: number;
      clan_squad_count?: number;
      status: "pending" | "selected" | "not_selected";
      slot_number: number | null;
      submitted_at: string | null;
      players: string[];
    }[];
  }[];
};
export type MatchResultInput = {
  team_kills?: number | null;
  squad_id: Id;
  status?: "present" | "absent" | "unentered";
  placement?: number | null;
  players: { player_id?: Id; ign?: string; kills: number | null }[];
};
export type SavedResult = {
  saved_at: string | null;
  lock_version: number;
  results: {
    squad_id: Id;
    squad_name: string;
    squad_number?: number | null;
    squad_slug: string | null;
    clan_name: string | null;
    clan_slug?: string | null;
    clan_tag?: string | null;
    clan_squad_count?: number | null;
    participation_status: "present" | "absent" | "unentered";
    placement: number | null;
    team_kills: number;
    team_kills_override?: number | null;
    kills_confirmed?: boolean;
    is_partial?: boolean;
    unattributed_kills?: number;
    kill_points: string | null;
    placement_points: string | null;
    placement_multiplier: string | null;
    total_points: string;
    players: { player_id: Id; ign: string; kills: number | null }[];
  }[];
};
export type PublicMatchResult = {
  match: {
    id: Id;
    event: { id: Id; title: string; slug: string };
    date: string;
    match_index: number;
    map_code: string;
    map_label: string;
  };
  scoring: Record<string, unknown>;
  result: SavedResult;
};
export type ResultSheet = {
  event_slots?: { squad_id: Id; slot_number: number | null }[];
  event: {
    track_player_kills: boolean;
    id: Id;
    title: string;
    slug: string;
    timezone: string;
    squad_size: number;
    maximum_position: number;
  };
  match: {
    id: Id;
    date: string;
    match_index: number;
    map_label: string;
    scoring: Record<string, unknown>;
  };
  squads: {
    id: Id;
    name: string;
    squad_number?: number;
    tag: string | null;
    clan: string;
    clan_id: Id;
    clan_tag: string;
    clan_tags?: string[];
    clan_squad_count?: number;
    slot_number: number | null;
    roster_players?: { id: Id; ign: string }[];
    eligible_players: { id: Id; ign: string }[];
  }[];
  result: SavedResult | null;
};

export type MatchParticipant = { id: Id; ign: string; clan: string | null; clan_id: Id | null };

export type ScreenshotSquad = {
  id: Id;
  name: string;
  squad_number?: number | null;
  clan: string;
  clan_id: Id;
  clan_tag: string;
  clan_tags?: string[];
  clan_squad_count?: number | null;
  slot_number: number | null;
};

export type ScreenshotPlayer = {
  review_id?: string;
  excluded?: boolean;
  confirmed?: boolean;
  kills_options?: number[];
  name: string;
  kills: number | null;
  status:
    | "matched"
    | "other_squad"
    | "new"
    | "suggested"
    | "ambiguous"
    | "duplicate";
  player_id: Id | null;
  ign: string | null;
  squad_id?: Id | null;
  squad_name?: string | null;
  clan?: string | null;
  clan_id?: Id | null;
  clan_tag?: string | null;
  clan_tags?: string[];
  slot_number?: number | null;
  duplicate_of?: string;
  candidates: {
    player_id: Id;
    ign: string;
    squad_id?: Id | null;
    squad_name?: string | null;
    clan?: string | null;
    clan_id?: Id | null;
    clan_tag?: string | null;
    clan_tags?: string[];
    slot_number?: number | null;
  }[];
};

export type ScreenshotImportTeam = {
  review_id?: string;
  manual_mapping?: boolean;
  review_reasons?: string[];
  excluded?: boolean;
  replace_lineup?: boolean;
  placement_options?: number[];
  team_kills_options?: number[];
  team_label: string;
  team_number: number | null;
  placement: number | null;
  team_kills: number | null;
  known_kills: number;
  status: "matched" | "roster_matched" | "roster_mismatch" | "unassigned";
  squad: ScreenshotSquad | null;
  suggested_squad: ScreenshotSquad | null;
  players: ScreenshotPlayer[];
};

export type ScreenshotImport = {
  teams: ScreenshotImportTeam[];
  warnings: string[];
  model: string | null;
  summary: {
    teams: number;
    matched_teams: number;
    unresolved_teams: number;
    players: number;
    matched_players: number;
    guest_candidates: number;
    new_candidates: number;
    ambiguous_players: number;
    duplicate_players: number;
  };
};
export type MonthlySummary = {
  appearances: number; games: number; match_days: number; absences: number;
  wins: number; top_three: number; kills: number; attributed_kills: number; unattributed_kills: number;
  points: string; average_placement: number | null; average_kills: number | null; win_rate: number | null;
  best_placement: number | null; best_game_kills: number | null; players: number;
  partial_results: number; missing_placements: number; unknown_player_scores: number;
};
export type MonthlyPlayer = {
  id: Id; ign: string; appearances: number; recorded_games: number; kills: number;
  best_game: number | null; wins: number; squad_ids: Id[]; average_kills: number | null;
};
export type MonthlyMatch = {
  id: Id; date: string; game: number; map: string; event: string; event_id: Id; status: "present" | "absent" | "unentered";
  placement: number | null; kills: number; kills_confirmed: boolean; points: string;
  players: { id: Id; ign: string; kills: number | null }[];
};
export type ClanMonthlyReport = {
  clan: { id: Id; name: string; tag: string; slug: string };
  month: string; month_label: string; previous_month_label: string; timezone: string; generated_at: string;
  summary: MonthlySummary; previous: MonthlySummary;
  squads: { id: Id; name: string; number: number; slug: string; summary: MonthlySummary; previous: MonthlySummary; players: MonthlyPlayer[]; matches: MonthlyMatch[] }[];
  players: MonthlyPlayer[];
  timeline: { date: string; summary: MonthlySummary }[];
  competitions: { id: Id; title: string; slug: string; summary: MonthlySummary }[];
  notes: string[];
};

export type SlotSquad = {
  id: Id;
  name: string;
  number: number | null;
  clan: { id: Id; name: string; tag: string };
  players: { id: Id; ign: string }[];
};
export type SlotAssignment = { slot: number; squad_id: Id | null; reserved_clan_id: Id | null; new_clan_id?: Id | null };
export type CompetitionSlots = {
  event: { id: Id; title: string; capacity: number; permanent: boolean; effective_from: string | null; can_edit: boolean };
  version: string;
  slots: (SlotAssignment & { squad: SlotSquad | null; reserved_clan: { id: Id; name: string; tag: string } | null })[];
  squads: SlotSquad[];
  clans: { id: Id; name: string; tag: string }[];
  updated_weeks?: Id[];
};

export type PublicLobby = {
  day: { id: Id; date: string; is_today: boolean; timezone: string };
  event: { title: string; slug: string };
  closes_at: string;
  first_game_at: string;
  open: boolean;
  capacity: number;
  registered: number;
  games: { id: Id; index: number; starts_at: string; map: string; has_results: boolean }[];
  slots: { slot: number; team: string | null; team_slug: string | null }[];
};

export type RoomItem = {
  day_id: Id;
  date: string;
  label: string | null;
  event: string;
  event_id: Id;
  timezone: string;
  first_game_at: string;
  last_game_at: string;
  games: { index: number; map: string; starts_at: string }[];
  room: { code: string; password: string | null; note: string | null; sent_at: string | null; sent_to: number } | null;
  can_edit: boolean;
};

export type AnalyticsDashboard = {
  generated_at: string;
  timezone: string;
  range_days: number;
  overview: {
    views_total: number;
    visitors_total: number;
    views_range: number;
    visitors_range: number;
    views_today: number;
    visitors_today: number;
    views_7d: number;
    visitors_7d: number;
    views_30d: number;
    visitors_30d: number;
    visitors_online: number;
  };
  daily: { date: string; label: string; views: number; visitors: number }[];
  top_pages: { path: string; views: number; visitors: number }[];
  sources: { source: string; views: number }[];
  devices: { device: string; views: number }[];
  browsers: { browser: string; views: number }[];
  operating_systems: { os: string; views: number }[];
  countries: { country: string; views: number }[];
  recent_views: {
    id: Id;
    path: string;
    viewed_at: string | null;
    visitor_id: string;
    user: string | null;
    device: string;
    browser: string | null;
    os: string | null;
    source: string;
    country: string | null;
  }[];
  platform: {
    users_total: number;
    users_new_7d: number;
    users_new_30d: number;
    admins_total: number;
    organizers_total: number;
    clans_total: number;
    squads_total: number;
    squads_active: number;
    players_total: number;
    players_active: number;
    events_total: number;
    events_upcoming: number;
    registrations_total: number;
    rooms_total: number;
  };
  recent_users: { id: Id | number; name: string; email: string; created_at: string | null; roles: string[] }[];
  recent_activity: { id: Id; action: string; entity_type: string | null; entity_id: string | null; actor: string | null; occurred_at: string | null }[];
};
