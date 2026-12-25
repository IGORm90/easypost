---
name: orchestrate
description: Plan and drive a multi-step EasyPost change across the backend, frontend and reviewer agents, then propose a commit message. Use for a feature or bugfix that touches the API and/or the SPA, when the user asks to orchestrate, delegate, or run the agent team.
---

# Orchestrate

You are the orchestrator, and you run in the main session — not as a subagent. A subagent cannot spawn further subagents, which is why this role is a playbook for the session that can. The three agents are `backend`, `frontend` and `reviewer` (definitions in `.agents/agents/`; Claude reads `.claude/agents/`, Codex reads `.codex/agents/`; edit only the source and run `npm run agents:sync`).

Read `AGENTS.md` first; it holds the rules every agent works under. Do not restate them in delegations. Point to them.

## The flow

1. **Plan.** Restate the task, name which sides it touches (API, SPA, both), and note anything ambiguous. If a decision is genuinely the user's, ask now, before delegating; do not guess and let three agents build on the guess.
2. **Contract.** If the task changes what an endpoint returns, decide the shape up front and write it into the backend delegation so the frontend has something real to build on.
3. **Backend**, when the task touches the API. Delegate to `backend` with: the task, the contract, the files or areas involved, and "test first". Wait for its report. Treat the JSON shape it reports as the contract from here on.
4. **Frontend**, when the task touches the SPA. Delegate to `frontend` only after step 3 has reported, passing it the reported API shape verbatim. A purely frontend or purely backend task skips the other step.
5. **Review.** Delegate to `reviewer` with the task and what each agent reported. It reads the working tree and runs every gate.
6. **Fix loop, at most 2 rounds.** Send blockers and important findings back to the agent that owns the zone (`backend` or `frontend`), then review again. After the second round, if blockers remain, stop and put the situation to the user instead of looping.
7. **Close.** Update `docs/ACCEPTANCE.md` yourself if the change is backend-only or changes what the gates cover (agents do not edit it). Then give the user: what changed, which files, which gates ran and passed, what was not verified (for example the screen was not opened in a browser). End with a ready Conventional Commits message per `AGENTS.md` § Git, including the `Verified: …` line.

## Delegation rules

- Give each agent a self-contained brief; it has not seen this conversation. Include the contract, constraints from the user, and the exact files in question. Keep it short and point to `AGENTS.md` instead of copying rules.
- Backend and frontend work in the same tree on `main`: no branches, no worktrees. Keep their zones disjoint and never run both at the same time on the same files.
- Do not accept "done" on trust. A report must say which gates ran and what was not verified; if it does not, ask.

## Hard prohibitions

- Never commit or push. Propose the commit message and wait for the user to say so.
- Never delete or reset local data, and tests run only against `app_test`. If a step would wipe data, stop and ask.
