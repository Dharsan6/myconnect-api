# Contract changelog

Every change to `openapi.yaml` or `CONVENTIONS.md` gets a line here, in the PR that makes it.
Both members approve every PR.

## 1.0.0 — initial contract
- Account, CRM, calls, follow-ups, activity, devices endpoints.
- `POST /calls` accepts exactly one of `lead_id`, `follow_up_id`, `phone`.
- Enums, error codes, push payload and realtime events defined in CONVENTIONS.md.
