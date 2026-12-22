import { useState } from "react";
import { api, ApiError } from "./api/client";
import { Shell, SignIn } from "./CompetitionManager";
import { storeToken } from "./authStorage";

function nextTarget(): string {
  const next = new URLSearchParams(window.location.search).get("next");
  return next && next.startsWith("/") && !next.startsWith("//") ? next : "/register";
}

function go(path: string) {
  window.history.pushState(null, "", path);
  window.dispatchEvent(new PopStateEvent("popstate"));
}

function accountError(error: unknown): string {
  if (error instanceof ApiError) {
    return [...new Set([error.message, ...Object.values(error.errors).flat()])].join(" ");
  }
  return "Couldn’t create the account. Please try again.";
}

export function SignInPage() {
  const next = nextTarget();
  const createHref = `/create-account?next=${encodeURIComponent(next)}`;
  return <Shell session={null} onLogout={() => undefined} section="register">
    <SignIn
      onSuccess={() => go(next)}
      eyebrow="AREWAVANTA ACCOUNTS"
      title="Sign in"
      intro="Sign in to manage your teams, account player pool and daily scrim registrations."
      createAccountHref={createHref}
    />
  </Shell>;
}

export function CreateAccountPage() {
  const next = nextTarget();
  const signInHref = `/sign-in?next=${encodeURIComponent(next)}`;
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    if (busy) return;
    if (password !== confirmation) {
      setError("The passwords do not match.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      const { data } = await api.register({
        name: name.trim(),
        email: email.trim(),
        password,
        password_confirmation: confirmation,
      });
      storeToken(data.token);
      go(next);
    } catch (caught) {
      setError(accountError(caught));
    } finally {
      setBusy(false);
    }
  }

  return <Shell session={null} onLogout={() => undefined} section="register">
    <section className="manage-login manage-recovery">
      <p className="manage-eyebrow">CREATE YOUR ACCOUNT</p>
      <h1>Create account<span>.</span></h1>
      <p>One account keeps your teams, player pool and daily scrim registrations together. After creating it, choose a team or create one for the day.</p>
      <form onSubmit={(event) => void submit(event)}>
        <label>
          Your name
          <input
            required
            maxLength={255}
            autoComplete="name"
            value={name}
            onChange={(event) => setName(event.target.value)}
            disabled={busy}
          />
        </label>
        <label>
          Email
          <input
            type="email"
            required
            maxLength={255}
            autoComplete="email"
            autoCapitalize="none"
            value={email}
            onChange={(event) => setEmail(event.target.value)}
            disabled={busy}
          />
        </label>
        <label>
          Password
          <input
            type="password"
            required
            minLength={12}
            autoComplete="new-password"
            value={password}
            onChange={(event) => setPassword(event.target.value)}
            disabled={busy}
          />
          <small>Use at least 12 characters.</small>
        </label>
        <label>
          Confirm password
          <input
            type="password"
            required
            minLength={12}
            autoComplete="new-password"
            value={confirmation}
            onChange={(event) => setConfirmation(event.target.value)}
            disabled={busy}
          />
        </label>
        {error && <div className="manage-error" role="alert">{error}</div>}
        <button className="manage-primary" disabled={busy}>
          {busy ? "Creating account…" : "Create account"}
        </button>
      </form>
      <a className="manage-auth-link" href={signInHref}>Already have an account? Sign in</a>
    </section>
  </Shell>;
}
