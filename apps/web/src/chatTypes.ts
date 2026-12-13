export type ChatCard =
  | { type: "table"; title: string; columns: string[]; rows: (string | number)[][]; notes: string[] }
  | { type: "action"; id: string; kind: "merge_players" | "add_alias"; summary: string; params: Record<string, string>; status: "pending" | "done"; result?: string };
export type ChatMessage = { role: "user" | "assistant"; text: string; cards?: ChatCard[]; steps?: string[]; at?: string };
export type ChatSummary = { id: string; title: string; event_id: string | null; updated_at: string };
export type ChatThread = { id: string; title: string; event_id: string | null; messages: ChatMessage[]; updated_at: string };
export type ChatAnswerEvent =
  | { type: "start" } | { type: "step"; label: string } | { type: "card"; card: ChatCard }
  | { type: "answer"; text: string; cards: ChatCard[]; title: string } | { type: "error"; message: string } | { type: "done" };
