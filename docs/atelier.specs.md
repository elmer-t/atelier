# Atelier — Design & Handoff Specification

**Version:** 1.1 (unified artifact model)
**Owner:** REDHEADIT
**Deployment target:** `atelier.example.com` (subdomain), plus a sandbox subdomain (see §6)
**Intended reader:** the engineer/agent building this app. This is a spec, not a tutorial — decisions are already made; where a decision was deliberately deferred it is flagged as **FUTURE**.

**Changes since 1.0:** the separate `Page` and `Attachment` entities are unified into a single **`Artifact`** with a `type` (`markdown` | `html` | `file`). A `file` artifact carries a `placement` (`stage` | `download`) so images, PDFs and office docs render in the viewer (browser-native) or sit in the downloads list, without per-format code. The app never decodes file formats — it streams bytes and the browser renders or downloads. See §3, §5, §7.

---

## 1. Purpose & scope

Atelier is a single-operator web application for presenting in-progress concepts and designs (for websites and applications) to clients. Each **project** bundles an ordered list of **artifacts**. An artifact is one of three types:

- **Markdown** — specs, design briefs, written documentation. Rendered server-side.
- **HTML** — rich, self-contained HTML/CSS/JS showcases (mockups, prototypes). Served with full fidelity inside a sandbox.
- **File** — any uploaded file (image, PDF, office document, zip, …). Browser-renderable files (images, PDFs) open in the viewer; the rest are downloads. A `placement` flag decides which, defaulting from the file's MIME type. The Creator can also keep a file to the admin area.

Projects are viewed via a shareable link. Access is controlled per project by a password (private) or open (public). This is a **presentation tool**, not a collaboration or client-account platform — link recipients never log in.

### Explicitly out of scope (v1)
- Client accounts / recipient logins.
- Multi-tenancy / hosting for other operators. (Each operator runs their own installation.)
- Per-artifact access control for markdown and HTML, or per Client (visibility is per-project; the one exception is a file with the `creator_only` placement, §5.4).
- In-app editing of HTML bundles (re-upload only).
- Content versioning / history (uploads replace).
- Link expiry.
- Analytics / view tracking.

---

## 2. Tech stack & environment

- **Framework:** Laravel (latest stable compatible with the target PHP).
- **PHP:** 8.4 (pinned).
- **Server:** existing LAMP box already running multiple Laravel sites. Apache vhosts.
- **DB:** MySQL/MariaDB (as per LAMP).
- **Markdown rendering:** `league/commonmark` (server-side, at request time).
- **Auth (admin):** Laravel's built-in authentication + user management. Multiple admin users supported (near-free via the framework); no custom roles required in v1.

---

## 3. Core concepts & data model

### 3.1 Entities

**Project**
- `id`
- `user_id` — nullable. The Creator who owns the project, set to whoever created it. Ownership decides **who gets notified** when feedback lands (§7.1) — it is not an access boundary; every Creator still reads every project from the admin area (§4.2). Nullable because rows predating ownership have none and deleting an operator nulls it rather than taking their projects with them; an unowned project notifies all Creators.
- `title`
- `slug` — unguessable, URL-safe token (e.g. 32+ chars, CSPRNG-generated). Used in shareable links.
- `status` — enum: `active` | `archived`.
- `visibility` — enum: `private` | `public`.
- `password_hash` — nullable. Set when `private`. Hashed (bcrypt/argon via Laravel `Hash`). **Never reversible.** Only an admin can rotate it; there is no "show password" feature.
- timestamps.

**Artifact** (belongs to Project)
- `id`, `project_id`
- `title`
- `type` — enum: `markdown` | `html` | `file`. Fixes the storage pipeline, the serving origin, and how the artifact renders (§5, §7).
- `placement` — enum: `stage` | `download` | `creator_only`, nullable. Only meaningful for `file` artifacts; `null` for markdown/html (which always stage). `stage` = renders in the viewer and appears in the sidebar; `download` = downloads-list only; `creator_only` = admin area only. A new upload takes its default from the MIME type (images, PDFs, text → `stage`; everything else → `download`), operator-overridable; a re-upload keeps the placement.
- `sort_order` — integer, manually set. All artifacts share one ordered list per project.
- For `markdown`: `body` (text) — the raw markdown, stored in DB. Associated uploaded images stored on disk, referenced relatively (see §5.2).
- For `html`: `bundle_path` + `entry_file` — the unpacked HTML bundle directory in sandbox storage and its entry point (see §6). No body in DB.
- For `file`: `stored_path`, `original_filename`, `mime_type`, `size_bytes` — the uploaded file in app storage (see §8).
- timestamps.

The per-type storage columns are nullable and only populated for their type; all type-specific *behaviour* (serving origin, on-disk cleanup, stage rendering) lives in per-type handlers keyed off `type`, not in `switch`/`match` scattered through the codebase.

### 3.2 Relationships
- Creator (User) 1—* Project, via `projects.user_id`.
- Project 1—* Artifact.
- Artifacts ordered by `sort_order` within a project, mixed types freely (e.g. brief → mockup → spec → mockup). Deleting a project cascades to its artifacts; each artifact's on-disk files are purged first (§8.2).

---

## 4. Access control & visibility

This is the most security-sensitive part of the design. Read carefully — artifact types have **different** protection models depending on the origin they are served from, and "private" does **not** mean "everything is locked."

### 4.1 Two protection models

Each artifact type declares an **origin**, which fixes its protection model:

| Artifact type | Origin | Where it lives | How it's protected |
|---|---|---|---|
| Markdown | App | The Laravel app | Password gate (if private) — real access control |
| File (image/PDF/office/…) | App | The Laravel app | Password gate (if private) — real access control |
| HTML (bundles) | Sandbox | Sandbox subdomain, static files | **Obscurity only** — unguessable path, no password gate ever |

App-origin artifacts (markdown, files) are always streamed through the app, so the project session/visibility check is enforced on every request — files are never linked from a public path.

**Implication (must be documented for the operator):** the sandbox serves HTML bundles by path with no authentication. Anyone who obtains a sandbox URL can view that mockup regardless of the project's `private`/`public` flag. Therefore:

- **Confidential content must live in markdown or file artifacts (app-gated), never in HTML bundles.**
- HTML mockups are treated as "safe to be obscurity-protected." This was an accepted design decision. If a future requirement demands truly gated HTML, escalate to signed/expiring iframe URLs (see §6.4 **FUTURE**).

### 4.2 Visibility semantics

- **`private`** — project requires the password. Viewer hits the link → password prompt → on success, a **session** is established for that project (password is **not** re-checked per artifact). All app-origin content (markdown, file artifacts — inline previews and downloads) is then viewable for the session. HTML bundles render via iframe (sandbox path is included in the page once the session is active).
- **`public`** — **fully open**. No password anywhere. The project is:
  - viewable by anyone with the link, no prompt, AND
  - **listed on a public index page** at the app root (see §7.3).
  - Its app content, files, downloads, and mockups are all open. The one exception is a Creator only file (below).
- **Creator only files** — whatever the project's visibility, a `file` artifact with `placement = creator_only` is not there for anyone outside the admin area: it is in no list or count, and its stage, file and download addresses return 404, to a signed-in Creator too. Agents do not see it either. The Creator opens it from the admin area. If it is the project's cover, the picture is served from the cover's address (§7.3).

### 4.3 Session handling
- Password entry sets a per-project session flag (e.g. keyed by project id in the session store).
- No expiry beyond normal session lifetime.
- Rotating a project's password should invalidate existing sessions for that project (simplest: bump a per-project token/version included in the session key).
- A **signed-in Creator skips the gate entirely** — they set the password and read every project from the admin area, so it would only stand between them and their own content (notably when following a comment link out of the Users panel). Their reads are also excluded from a project's view counts, which describe the audience. Archived and expired projects still 404 for everyone, Creator included (§9).

---

## 5. Content pipelines

The artifact *concept* is unified, but each type has a **distinct storage pipeline**. Do not try to collapse the pipelines into one — they differ in where bytes live and which origin serves them. What *is* unified is the model, the admin flow, and the ordered list.

### 5.1 Markdown artifacts
- Authored via the admin UI: paste/enter markdown in a form (textarea), or upload a `.md` file (same result — stored as text in `Artifact.body`).
- Rendered server-side at request time with CommonMark.
- **Sanitization:** markdown may contain raw HTML (intentional escape hatch). Because markdown renders on the app's own origin, run rendered output through an HTML sanitizer to strip script/dangerous content. Rich/interactive content belongs in HTML artifacts, not markdown.
- **Diagrams:** a fenced code block with the language `mermaid` is drawn as a diagram in the browser (#49). The server still sends it as a sanitized code block; Mermaid is bundled with the app, loaded only on a page that has a diagram, and runs with `securityLevel: 'strict'`. A diagram is not a comment Anchor target.
- **Editing:** edit-in-place in a textarea in the admin UI.

### 5.2 Markdown images
- Images used in markdown are uploaded alongside the markdown artifact and referenced by relative path.
- Metadata is removed at upload, as for file artifacts (§5.4).
- Store under app storage (see §8), served by the app. These are a sub-resource of the markdown artifact, **not** a `file` artifact of their own.
- These are app-origin artifacts, distinct from sandbox HTML artifacts.

### 5.3 HTML artifacts (bundles)
- An HTML artifact is **not a single file** — it is an HTML entry point plus a folder of artifacts (CSS/JS/images) with relative links.
- **Upload = zip or a single HTML file.** Admin uploads a `.zip`; the app unpacks it into a per-project/per-artifact directory in **sandbox storage** (§6). A plain `.html`/`.htm` file is stored there as a one-file bundle, always named `index.html`.
- HTML concepts are **self-contained** — they never call the Atelier backend (no forms posting to the app, no API). This keeps the sandbox origin airtight.
- **Editing = re-upload the zip or HTML file** (replaces the bundle). No in-app editing. This asymmetry with markdown is intentional and accepted.
- On unpack: strip symlinks and path-traversal entries from the zip (untrusted-input hygiene, even though the operator is the uploader). Identify the entry file (e.g. `index.html`; if absent, require the operator to specify it).

### 5.4 File artifacts
- **Upload = the file itself.** Admin uploads any file; it is stored under app storage (see §8) with its original filename, MIME type and size recorded.
- **The app never decodes formats.** Serving is format-agnostic: the file is streamed through the app (gated by the project session) with its stored `Content-Type`. Rendering is the **browser's** job — modern browsers render images and PDFs (and some office formats) inline and fall back to downloading anything they can't. This is why serving has no per-format code and there are no `image`/`pdf`/`office` artifact subtypes.
- **Uploading has one exception: metadata in images.** At upload, before the file is stored, a JPEG, PNG, WebP or GIF loses everything that is not needed to draw the picture: the position and time of a photo, its maker, previews, text, and any bytes behind the picture (#57). This applies to every placement, downloads included. The picture data is copied, not decoded, so the picture does not change; the colour profile, the animation and the orientation stay. A damaged image is refused, because its metadata cannot be found. Images that were stored before this rule are cleaned with `php artisan atelier:remove-image-metadata`. Other file types keep their metadata, and so do images inside HTML bundles.
- **`placement`** decides where the file surfaces (§7.1): `stage` files render in the viewer (inline, with a download button); `download` files appear only in the downloads list; `creator_only` files appear only in the admin area. The default for a new upload is inferred from its MIME type, operator-overridable.
- **Two dispositions, one file:** stage rendering requests the file with `Content-Disposition: inline`; the download action requests it with `attachment`. Both go through the same gated controller.
- **Editing = re-upload** (replaces the stored file) and/or change title/placement. A re-upload keeps the placement, so it never publishes a Creator only file.
- **Comments stay with the file.** While a file is Creator only or a download, its rail is closed: nobody can read, post or resolve there, and its Replies do not raise the reply banner. The Creator still sees its Comments in the admin area. They are back when the file returns to the stage.

---

## 6. Sandbox architecture (HTML isolation)

### 6.1 Why
Serving arbitrary HTML/JS from the app's own origin would let uploaded scripts access the app's cookies/session/localStorage (stored-XSS / phishing surface on `example.com`). HTML artifacts are therefore served from an **isolated origin** and embedded via iframe.

### 6.2 Topology (single box)
- **App vhost:** `atelier.example.com` → Laravel app (PHP). Serves the app shell, markdown, file artifacts (inline previews and downloads), admin.
- **Sandbox vhost:** e.g. `sandbox.example.com` → **static file server only. No PHP. No Laravel.** Its `DocumentRoot` points at the HTML bundle storage directory.
- **Shared storage, no file movement:** the app (during upload) unpacks bundles directly into the directory that is the sandbox vhost's docroot. One write, two read paths. Do **not** store HTML bundles under Laravel's `storage/app` (permissions friction); use a dedicated top-level directory, e.g. `/var/www/atelier-sandbox/`, owned appropriately so the app can write and the sandbox vhost can read.

Directory layout (illustrative):
```
/var/www/atelier-sandbox/
  <project-sandbox-token>/
    <artifact-id>/
      index.html
      artifacts/...
```

### 6.3 Rendering
- App renders a project page shell (sidebar + main stage) on the app origin.
- HTML artifacts render as an `<iframe>` in the main stage, `src` pointing at the sandbox origin, with a restrictive `sandbox` attribute on the iframe (allow scripts as needed for the mockup, but the cross-origin boundary is the primary protection — the iframe cannot reach app cookies because it's a different origin).
- Sandbox paths use an **unguessable per-project token** (separate from, or derived independently of, the project slug) so bundle URLs aren't trivially enumerable.

### 6.4 FUTURE — gated HTML
If confidential HTML is ever required: generate short-lived **signed/expiring iframe URLs** in the app and validate the signature at the sandbox (lightweight rewrite/verification). Not built in v1. Until then, confidential material must not be placed in HTML bundles.

---

## 7. Public-facing UX

### 7.1 Project view (the "stage")
- **Sidebar:** ordered list of the project's **stage artifacts** (markdown, html, and `file` artifacts with `placement = stage`), in `sort_order`. Clicking one loads it in the main stage:
  - markdown → rendered HTML in the stage (app origin).
  - html → iframe in the stage (sandbox origin).
  - file (stage) → browser-native inline render (image `<img>`, PDF/office `<iframe>`), streamed inline from the app origin, with a per-item download button. If the browser can't render the type, it falls back to downloading.
- **Downloads section:** separate from the sidebar. Lists `file` artifacts with `placement = download`. These do not "open in the stage" — they download.
- Keep the sidebar and downloads list visually/functionally separate (do not merge into one list). The split is now driven by `placement`, not by separate entities. A download-only file is never reachable via the stage route. A Creator only file is in neither list.
- **Stage bar:** a fixed strip above the three columns, divided into the same three columns. Carries the link back to the index, the project and current artifact titles, a toggle for each side panel, focus mode (both panels away at once), and the light/dark/system appearance choice. Panel state is remembered on the device, so it survives navigating between artifacts. Shortcuts: `[` pages, `]` feedback, `F` focus, `Esc` leaves focus.

### 7.2 Access flow
- Link → if `private` and no active session: password prompt → on success, session established → project view.
- Link → if `public`: straight to project view.

### 7.3 Public index
- A public index page at the app root (`atelier.example.com`) lists **all `public` projects** whose link works (archived and expired projects are not listed; see §9).
- Each entry links to that project's view, with its cover and the number of its artifacts (Creator only files not counted).
- The cover is an image artifact the Creator picks, of any placement, served unchanged from `p/{slug}/cover` under the project's access rules. The address stays the same when the cover changes, and the original filename is not sent.
- Private projects never appear on the index.

---

## 8. Admin area

Behind Laravel auth (admin login). Multiple admin users supported.

### 8.1 Required features
- **Project list view** — all projects, showing title, status (`active`/`archived`), visibility (`private`/`public`), and the shareable link. Filter/sort desirable but not required.
- **Create / edit project** — title, generate/regenerate slug, set status, set visibility, set/rotate password (private only; set-and-forget, hashed, never displayed).
- **Manage artifacts** within a project (one unified manager, one ordered list):
  - add markdown artifact (paste/upload `.md` + optional images), edit body in place.
  - add HTML artifact (upload zip or HTML file → write to sandbox), re-upload to replace.
  - add file artifact (upload any file); choose `placement` (defaulted from MIME), re-upload to replace (keeps the placement).
  - set/reorder `sort_order` (manual ordering across all types).
  - delete artifact (purges its on-disk files).
- **Comment moderation** — the Creator edits or deletes any Comment, from one page that lists the Comments of all projects (`admin/comments`, archived and expired projects included), from a User's page and from the feedback rail. A Comment edited by someone other than its author says so to everyone who can see it; the previous text is not kept. Deleting a root Comment deletes its Thread. Both carry through to the copies in the notification bell.
- **Status control** — toggle `active`/`archived` per project.
- **Visibility control** — toggle `private`/`public` per project.

### 8.2 Storage split (summary)
- **App storage** (Laravel `storage/`): markdown bodies (DB), markdown images, file artifacts.
- **Sandbox storage** (`/var/www/atelier-sandbox/`, served by sandbox vhost): unpacked HTML bundles only.
- **DB:** projects, artifacts (markdown bodies + html bundle refs + file metadata), admin users.
- **Cleanup:** deleting an artifact (or its project) purges its artifacts via a per-type handler — markdown = nothing on disk, html = its sandbox bundle directory, file = its stored file. Project deletion also removes the whole per-project sandbox tree as a safety net; DB rows cascade.

---

## 9. Status behaviour

- **`active`** — normal. Viewable via link; if public, listed on the index.
- **`archived`** — **hard-disabled** (decided). Retained in the DB but not reachable: not listed on the public index, and a direct link (project view **or** password gate) returns 404. A project page that was already open stops working too: the same check runs on its Livewire requests. Un-archiving restores access.

---

## 10. Security checklist (implementer must verify)

- [ ] HTML bundles are served **only** from the sandbox origin, never from the app origin.
- [ ] Sandbox vhost runs **no** application code (static only).
- [ ] App origin never links directly to raw uploaded files that bypass access checks (file artifacts — inline previews and downloads — streamed through a controller that checks the project session/visibility).
- [ ] The file controller serves only `file`-type artifacts scoped to the project in the URL; it never serves a foreign project's artifact, and serves a Creator only file only to the admin area or as the project's cover.
- [ ] No directory indexing (`Options -Indexes`) on any vhost, especially sandbox.
- [ ] Markdown-rendered output is sanitized before serving.
- [ ] Zip unpacking strips symlinks and rejects path-traversal (`../`) entries.
- [ ] Passwords hashed (never reversible, never displayed); rotation invalidates existing project sessions.
- [ ] Slugs and sandbox tokens generated with a CSPRNG, long enough to resist enumeration.
- [ ] Private project content (markdown/files) is genuinely gated; operator is aware HTML mockups are obscurity-only.

---

## 11. Data protection (GDPR / ePrivacy)

Atelier is deployed in the EU (`atelier.example.com`) and processes client personal data, so the following baseline is a launch requirement, not an enhancement. It is scoped to a **single-operator** tool that captures client contact details at comment time (ADR-0003); a full consent-management platform and multi-tenant DPAs are out of scope.

### 11.1 What is processed
- **Name + email** of a commenter, captured at comment time (never at view time). Pure viewers stay anonymous.
- The **`atelier_commenter` cookie** — a persistent (up to one year) reference to the commenter's identity, set **only** as a direct result of the visitor choosing to comment, so they don't re-enter their details on return visits. Because it is set solely to deliver the commenting the visitor actively requested, the point-of-capture notice discloses it and treats submitting identity as informed consent; no separate cookie banner is used.

### 11.2 Disclosures (implemented)
- A **privacy policy** page at `/privacy` (`route('privacy')`) states what is collected, why, the legal basis (legitimate interest, engaged only on choosing to comment), retention, the cookie, data-subject rights, and a contact address (`config('atelier.privacy.*')`).
- The policy is linked from the **public index**, the **public project page**, and the **comment identity-capture prompt**.
- The identity-capture prompt carries a **plain-language notice** of what is collected and why, and that a cookie remembers the visitor.

### 11.3 Retention & erasure
- **Retention:** client PII is kept for as long as the project is active; it is erased on request or when the project is deleted (project deletion cascades its comments — §8.2). The exact wording shown to data subjects is `config('atelier.privacy.retention')`, to be confirmed with the owner (REDHEADIT) before shipping copy.
- **Erasure (right to be forgotten):** an operator runs `php artisan atelier:forget-client {email}` to fulfil a request. `ClientDataEraser` anonymises the Client `User` (identifying name replaced, email re-pointed to an unroutable `@atelier.invalid` address, remember-token cleared) and **redacts the bodies of the comments they authored**, both in `comments` and in the copies the bell keeps in `notifications`, while keeping every `Comment` row so Thread structure, replies, and resolution state are preserved. Only Client-role Users are erasable this way — the command refuses Creators/Agents, guarding the operator's own account.
- **Known limitation:** erasure scrubs the requester's identity and their *own* comment bodies, but does not scrub the requester's name/email if another participant quoted it verbatim inside *their* comment. Redacting a third party's feedback is a manual operator judgement, so it is left out of the automated path.

### 11.4 Confirm with owner
- Final legal-basis and retention wording for the published privacy policy (see §13).

## 12. Naming

Product name: **Atelier**. Internal-facing (REDHEADIT), formal register; connotes a studio of work-in-progress, which matches the tool's purpose. Deployment subdomain `atelier.example.com`.

---

## 13. Open items to confirm with owner

1. Sandbox subdomain final name (`sandbox.example.com` assumed).
2. Final legal-basis and retention wording for the privacy policy (§11).

### Resolved
- ~~Archived projects: link-reachable-but-hidden, or hard-disabled?~~ → **hard-disabled** (§9).
- ~~PHP version pin (8.3 vs 8.4)?~~ → **8.4** (§2).