export type IntakeCandidate = { id: string; ign: string; clan_id: string | null; confidence: number };
export type IntakeLine = {
  printed: string; kills: number | null; player_id: string | null; ign: string | null;
  status: "matched" | "probable" | "linked" | "new" | "ambiguous" | "unattributed" | "unreadable" | "skipped";
  create: boolean; guest: boolean; confidence: number; reason: string; candidates: IntakeCandidate[]; merged: string[];
};
export type IntakeIssue = {
  level: "info" | "warning" | "needs_you"; code: string; text: string;
  slot?: number | null; name?: string; candidates?: IntakeCandidate[]; names?: string[];
  suggested?: { slot: number; squad_id: string; name: string } | null;
};
export type IntakeRow = {
  key: string; slot: number | null; squad_id: string | null; squad_name: string | null; clan: string | null;
  status: "matched" | "unassigned" | "out_of_slot"; placement: number | null; team_kills: number | null; unattributed_kills: number;
  players: IntakeLine[]; suggested_squad: { slot: number; squad_id: string; name: string } | null;
  penalty: { points: number; reason: string } | null; issues: IntakeIssue[];
};
export type IntakeStats = { teams: number; players: number; matched: number; probable: number; new: number; unattributed: number; questions: number };
export type IntakeDraftBody = {
  rows: IntakeRow[]; issues: IntakeIssue[]; questions: IntakeIssue[]; stats: IntakeStats;
  squads: { slot: number; squad_id: string; name: string; clan: string | null }[]; squad_size?: number;
};
export type IntakeDraft = {
  id: string; event_id: string; status: "reading" | "ready" | "failed" | "published" | "discarded" | "undone"; version: number; error: string | null;
  match: { id: string; date: string; game: number; map: string | null } | null;
  game: { source: string; certain: boolean; ranked: { match_id: string; date: string; game: number; score: number; reasons: string[] }[] } | null;
  draft: IntakeDraftBody | null; can_undo?: boolean; rule_wrong_slot_zero?: boolean; warnings: string[]; drops: string[]; files: { id: string; name: string }[]; published_at: string | null; updated_at: string | null;
};
export type IntakeGameState = "empty" | "upcoming" | "saved" | "reading" | "failed" | "needs_you" | "ready";
export type IntakeBoard = {
  event: { id: string; title: string }; today: string;
  days: { date: string; label: string | null; games: { match_id: string; game: number; map: string | null; state: IntakeGameState; saved_teams: number; draft: { id: string; teams: number | null; questions: number } | null }[] }[];
  unplaced: { id: string; status: string; teams: number | null }[];
};
export type IntakePublishResult = { saved_teams: number; held: { key: string; slot: number | null; placement: number | null; team_kills: number | null }[]; created_players: number; lock_version: number };
export type IntakeOp = Record<string, unknown> & { op: "set_game" | "link" | "skip" | "create" | "row" | "kills" | "drop" | "restore" | "squad" | "rebase" | "penalty" | "ruling" };
export type IntakeImpact = { teams: number; rows: { squad_id: string; clan: string | null; slot: number | null; before_rank: number | null; after_rank: number; before_points: string; after_points: string }[] };
export type IntakeMemory = { aliases: { id: string; alias: string; player: string | null; source: string | null; created_at: string | null }[]; rules: { kind: string; active: boolean }[] };
