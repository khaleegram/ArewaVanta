export type RegistrationTeam = { id: string; name: string; clan_id: string; clan: string | null; owned: boolean };
export type RegistrationPoolPlayer = { id: string; ign: string; clan_id: string | null };
export type RegistrationSlot = { slot: number; registration: { id: string; squad_id: string; team: string; clan: string | null; starter_count: number; starters: { id: string; ign: string | null }[] | null } | null };
export type RegistrationDay = {
  day: { id: string; date: string; label: string | null; event: string; event_id: string; timezone: string };
  closes_at: string; open: boolean; capacity: number; registered: number; slots: RegistrationSlot[]; can_override: boolean;
  mine: { squad_id: string; slot: number; player_ids: string[] }[];
  unregistered: { id: string; name: string; clan: string | null; owner: string | null }[] | null;
};
export type RegistrationData = { can_override: boolean; teams: RegistrationTeam[]; pool: RegistrationPoolPlayer[]; days: RegistrationDay[] };
