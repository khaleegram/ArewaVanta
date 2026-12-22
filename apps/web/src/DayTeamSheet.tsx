import type { RegistrationDay } from "./registrationTypes";
import { Icon } from "./ui";

const longDay = (date: string) => new Date(`${date}T12:00:00`).toLocaleDateString("en-GB", { weekday: "long", day: "numeric", month: "long" });

/** Printable registered-teams sheet for the selected event day, available to organizers. */
export default function DayTeamSheet({ day }: { day: RegistrationDay }) {
  const rows = day.slots
    .filter((slot) => slot.registration)
    .map((slot) => ({ slot: slot.slot, registration: slot.registration! }));
  const totalPlayers = rows.reduce((sum, row) => sum + (row.registration.starters?.length ?? row.registration.starter_count), 0);
  const openSlots = Math.max(0, day.capacity - day.registered);
  const date = longDay(day.day.date);
  const printedAt = new Date().toLocaleString("en-GB", { day: "numeric", month: "short", year: "numeric", hour: "numeric", minute: "2-digit" });

  return <>
    <section className="dr-roster" aria-labelledby="dr-roster-title">
      <header className="dr-roster-head">
        <div>
          <span className="dr-kicker">TEAM SHEET</span>
          <h2 id="dr-roster-title">Registered teams & players</h2>
          <p>{date} · {day.day.event}</p>
        </div>
        <button type="button" className="dr-print-btn" onClick={() => window.print()}>
          <Icon name="print" /> Print team sheet
        </button>
      </header>
      <div className="dr-roster-stats" aria-label="Registration summary">
        <span><b>{day.registered}</b> team{day.registered === 1 ? "" : "s"}</span>
        <span><b>{totalPlayers}</b> player{totalPlayers === 1 ? "" : "s"}</span>
        <span><b>{openSlots}</b> open slot{openSlots === 1 ? "" : "s"}</span>
      </div>
      {rows.length === 0
        ? <p className="dr-roster-empty">No teams have registered for this day yet.</p>
        : <ul className="dr-roster-list">
          {rows.map(({ slot, registration }) => {
            const players = registration.starters ?? [];
            const namedCount = players.length || registration.starter_count;
            return <li key={slot}>
              <span className="dr-slot-badge" aria-label={`Slot ${slot}`}>{slot}</span>
              <div className="dr-roster-team">
                <strong>{registration.team}</strong>
                <small>{registration.clan ?? "No clan"} · {namedCount} player{namedCount === 1 ? "" : "s"}</small>
                <div className="dr-roster-players">
                  {players.length > 0
                    ? players.map((player, index) => <span key={player.id ?? `${slot}-${index}`}>{player.ign?.trim() || "Unnamed player"}</span>)
                    : <em>Players not named yet</em>}
                </div>
              </div>
            </li>;
          })}
        </ul>}
    </section>

    <section className="dr-print-sheet" aria-label="Printable team sheet">
      <header className="dr-print-head">
        <div>
          <small>AREWAVANTA · DAILY SCRIMS</small>
          <h1>{day.day.event}</h1>
          <p>{date}</p>
        </div>
        <div className="dr-print-counts">
          <b>{day.registered} team{day.registered === 1 ? "" : "s"}</b>
          <span>{totalPlayers} named player{totalPlayers === 1 ? "" : "s"}</span>
          <span>{openSlots} open slot{openSlots === 1 ? "" : "s"}</span>
        </div>
      </header>
      <table>
        <thead><tr><th>Slot</th><th>Team</th><th>Players</th></tr></thead>
        <tbody>
          {rows.length === 0
            ? <tr><td colSpan={3}>No teams registered for this day yet.</td></tr>
            : rows.map(({ slot, registration }) => {
              const players = registration.starters ?? [];
              return <tr key={slot}>
                <td>{slot}</td>
                <td>{registration.team}{registration.clan ? <small>{registration.clan}</small> : null}</td>
                <td>{players.length > 0 ? players.map((player) => player.ign?.trim() || "Unnamed player").join(", ") : "Players not named yet"}</td>
              </tr>;
            })}
        </tbody>
      </table>
      <p className="dr-print-foot">Generated {printedAt} · arewavanta.com/register</p>
    </section>
  </>;
}
