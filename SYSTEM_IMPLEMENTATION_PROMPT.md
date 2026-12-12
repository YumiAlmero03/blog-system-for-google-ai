# Google AI Studio Frontend & SEO Integration Prompt

Use this prompt inside **Google AI Studio Apps** ([aistudio.google.com/apps](https://aistudio.google.com/apps)) to generate a fast, SEO-first frontend website that integrates directly with this PHP CMS backend's public APIs (Blogs, Games/Slots, Sports/Odds, Play Now Tracking, Live Chat, Support Tickets, and SEO Settings).

---

## How to Use

1. Copy everything inside the **Copy-Paste Prompt for Google AI Studio** code block below.
2. Fill in the **Project Brief** section at the top with your:
   - **Main Keyword / Brand**
   - **Reference Website**
   - **Pages & Target Keywords**
3. Paste it into [https://aistudio.google.com/apps](https://aistudio.google.com/apps) and build.
4. During preview inside Google AI Studio, the app automatically uses clean fallback demo data when the PHP backend isn't reachable. Once deployed to your aaPanel/web server alongside `/api/`, `/game-api/`, and `/odds-api/`, it automatically loads live data from your CMS.

---

## Copy-Paste Prompt for Google AI Studio

```markdown
You are building a production-ready, **mobile-first**, SEO-optimized frontend website (React + TypeScript + Tailwind CSS) that connects to an existing PHP CMS backend via its public REST APIs.

---

### 1. Project Brief (User Inputs)

- **Main Keyword / Brand Name:** `<YOUR_MAIN_KEYWORD_OR_BRAND>`
- **Production Domain / Base URL:** `<https://yourdomain.com>`
- **Reference Website (visual layout & UX inspiration ONLY — write 100% original copy, brand identity, and assets; never copy brand names, logos, or text):** `<https://reference-website.example>`
- **Target Market / Locale:** `<e.g., Philippines / en-PH>`
- **Primary CTA / Auth Redirect Destinations (configured via `.env`):**
  - Login Redirect URL: `<https://target-platform.example/login>`
  - Register Redirect URL: `<https://target-platform.example/register>`
  - Play Now Redirect URL: `<https://target-platform.example/playnow>`
  - Promo Code Redirect URL: `<https://target-platform.example/register?promo={code}>`
- **Pages & Target Keywords:**
  - `/` (Home) — Keywords: `<primary keyword, secondary keywords>`
  - `/games/` (or `/slots/`) — Keywords: `<games hub keywords>`
  - `/games/:slug/` (Dynamic Game Detail) — Data from `GET /game-api/game.php?slug=:slug`
  - `/blogs/` (Blog Hub) — Keywords: `<blog hub keywords>`
  - `/blogs/:slug/` (Dynamic Blog Article) — Data from `GET /api/blog.php?slug=:slug`
  - `/sports/` (Sports & Odds — include if applicable) — Data from `GET /odds-api/sports.php`
  - `/support/` (Support & Contact — include if applicable) — Uses Live Chat + Ticket APIs
  - `<Add any additional custom pages and their exact target keywords here, one per line>`
    - `/<page-1>/` — Keywords: `<keywords>`
    - `/<page-2>/` — Keywords: `<keywords>`

---

### 2. Frontend Architecture & Google AI Studio Preview Compatibility

1. **Centralized API Client (`src/lib/api.ts`)**:
   - Read optional `import.meta.env.VITE_API_BASE_URL || ''` so production uses same-origin relative URLs (`/api/...`, `/game-api/...`, `/odds-api/...`) with zero hardcoded localhost URLs.
   - Add a `resolveAssetUrl(path: string)` helper that prefixes relative `/uploads/...` paths with `API_BASE_URL` when hosted on a separate frontend origin, and returns absolute `https://` URLs unchanged.
   - Use `AbortController` timeouts (e.g. 12s) and graceful JSON error handling.
   - **Automatic Preview Fallback**: When the PHP backend is unavailable (such as inside Google AI Studio preview where `/api/*.php` returns HTML/404 or fails to connect), fall back cleanly to realistic, keyword-relevant mock data matching the exact API response schemas below so every page, game card, blog article, category filter, and modal previews smoothly. Never hardcode a toggle that disables live APIs in production—always attempt the real API first.
2. **Frontend Environment Variables (`.env` & `.env.example`)**:
   - Create a `.env.example` documenting all public frontend variables (never include backend secrets):
     ```env
     # Optional API origin override (leave empty in production for same-origin /api, /game-api, /odds-api)
     VITE_API_BASE_URL=""

     # Canonical production site URL (used for canonicals, OG URLs, and robots.txt Sitemap)
     VITE_SITE_URL="https://yourdomain.com"

     # Search engine indexing switch:
     # false = staging/preview (<meta name="robots" content="noindex, nofollow"> + Disallow: / in robots.txt)
     # true  = live production (<meta name="robots" content="index, follow"> + Allow: / in robots.txt)
     VITE_ROBOTS_INDEX="false"

     # Login, Register, Play Now & Promo Code redirect destinations
     VITE_LOGIN_URL="https://target-platform.example/login"
     VITE_REGISTER_URL="https://target-platform.example/register"
     VITE_PLAYNOW_URL="https://target-platform.example/playnow"

     # Fallback redirect target for /promo-code/:code or promo claim forms (supports {code} placeholder)
     VITE_PROMO_REDIRECT_URL="https://target-platform.example/register?promo={code}"
     ```
   - Create a shared `src/lib/redirects.ts` helper that validates configured URLs (allowing only `https://`, `http://`, or site-relative `/...`), fires non-blocking `POST /api/playnow-click.php` tracking (`keepalive: true`), and performs the redirect so Login, Register, Play Now, and Promo Code buttons/routes all stay consistent.
3. **Security & Privacy Rules**:
   - Never include, reference, or request admin endpoints (`/admin/*`) or server secrets (`SLOTSLAUNCH_API_SECRET`, `OPENROUTER_API_KEY`, `ADMIN_JWT_SECRET`, `BLOG_POST_API_KEY`) in frontend code or `VITE_*` variables.
   - Never construct signed SlotsLaunch iframe URLs on the client—always use `game.iframeUrl` or `GET /api/slotlaunch-embed.php`.
4. **Mobile-First Design & UX Standards (Strict Priority)**:
   - **Design for mobile viewports (`360px–430px`) FIRST**, then progressively enhance upward using Tailwind's mobile-first breakpoints (`sm:`, `md:`, `lg:`, `xl:`)—never build a desktop layout squeezed onto mobile.
   - **Zero horizontal page overflow** at `360px` width across all pages, cards, blog `content_html`, comparison tables (`overflow-x-auto` wrapper), and embedded iframes.
   - **Thumb-friendly navigation & touch targets**:
     - Minimum `44x44px` touch targets on all buttons, nav items, filter pills, and FAQ toggles.
     - Compact sticky mobile header with brand logo + prominent **Login** / **Register** redirect buttons visible immediately (plus drawer menu or sticky bottom navigation bar on mobile for primary sections like Home, Games, Blogs, Sports, Support, respecting `env(safe-area-inset-bottom)`).
     - Use single-row horizontally scrollable pill strips (`overflow-x-auto`, hidden scrollbar) for category/provider filters on mobile instead of tall wrapped filter walls.
   - **Mobile readability & hierarchy**: clear typography scale (15–16px body text, comfortable line-height, concise hero above the fold on phones with immediate primary CTA), clean card grids (2-column compact game cards on mobile scaling to 3–5 columns on tablet/desktop; 1-column blog cards scaling to 2–3 columns).
   - Match the visual polish, mood, and UX flow of the **Reference Website**, adapted cleanly for the brand's identity and keyword niche, with skeleton loaders, clear empty states, and retryable error states.
   - **Mobile Core Web Vitals**: lazy-load below-the-fold images (`loading="lazy" decoding="async"`), reserve explicit image aspect ratios (`aspect-video`, `aspect-[4/3]`, fixed avatar sizes) to eliminate CLS, and keep mobile hero LCP lightweight without heavy blocking animations.

---

### 3. Technical SEO & On-Page SEO Requirements (Strict)

1. **Clean History Routing (No Hash URLs)**:
   - Use clean paths (`/`, `/games/`, `/games/:slug/`, `/blogs/`, `/blogs/:slug/`, `/sports/`, and all custom pages from the brief) — never `#/route`.
   - Also route `/blog/:slug/` as an alias to the blog detail view so links from backend content (`blog.content_html`) and chat always resolve.
2. **Dynamic Per-Route `<head>` SEO Component (`src/components/SeoHead.tsx`)**:
   - Load global site SEO defaults once on startup via `GET /api/settings/seo.php`.
   - Dynamically update on every route transition:
     - `<title>` (50–60 chars, primary keyword near front; use `blog.seoTitle` on articles, `game.seo.title` on games, and `settings.default_seo_title` as fallback)
     - `<meta name="description">` (140–160 chars, compelling & keyword-aligned; use `blog.excerpt`, `game.seo.description`, or `settings.default_meta_description`)
     - `<link rel="canonical">` (absolute URL using `settings.website_url` or `window.location.origin` + clean route path, without tracking query params)
     - `<meta name="robots" content="...">` controlled by `VITE_ROBOTS_INDEX`:
       - Treat `VITE_ROBOTS_INDEX` as enabled only when its value is `"true"` or `"1"` (default `false` so staging/preview builds are never accidentally indexed).
       - When `VITE_ROBOTS_INDEX` is `false`: force `<meta name="robots" content="noindex, nofollow">` on **every** route (both in static `index.html` via Vite `transformIndexHtml` and dynamically in `<SeoHead>`).
       - When `VITE_ROBOTS_INDEX` is `true`: emit `<meta name="robots" content="index, follow">` on indexable pages, while still using `noindex, follow` on 404 or filtered search-result pages.
     - **Redirect routes (`/login`, `/register`, `/signup`, `/playnow`, `/promo-code/:code`, `/bonus/:code`)**: ALWAYS emit `<meta name="robots" content="noindex, nofollow">` even when `VITE_ROBOTS_INDEX="true"`, so thin redirect URLs are never indexed.
     - Also generate `robots.txt` from `VITE_ROBOTS_INDEX` during the Vite build (via a small plugin in `vite.config.ts`):
       - `false`: `User-agent: *\nDisallow: /`
       - `true`: `User-agent: *\nAllow: /\nDisallow: /admin/\nDisallow: /promo-code/\nSitemap: <VITE_SITE_URL>/sitemap-index.xml`
     - Open Graph (`og:type`, `og:title`, `og:description`, `og:url`, `og:image`, `og:site_name`) and Twitter Cards (`twitter:card="summary_large_image"`, `twitter:title`, `twitter:description`, `twitter:image`).
   - Inject verification and analytics scripts dynamically from `GET /api/settings/seo.php` if non-empty:
     - `google_search_console_verification` → `<meta name="google-site-verification" content="...">`
     - `google_tag_id` (GTM) and/or `google_analytics_id` (GA4) injected once without duplicates.
   - Include the escaped `settings.ahrefs_site_verification` token in `<meta name="ahrefs-site-verification" content="...">` in the homepage's initial HTML `<head>` when configured. [Ahrefs ownership verification](https://help.ahrefs.com/en/articles/3275938-verifying-ownership-of-your-project-or-website)
3. **Semantic HTML & Keyword Architecture**:
   - Use proper landmarks: `<header>`, `<nav aria-label="...">`, `<main>`, `<article>`, `<section>`, `<footer>`.
   - **Strictly one `<h1>` per page** containing the page's primary keyword naturally.
   - Structure every landing page with clear `<h2>` and `<h3>` subheadings covering its secondary keywords, concise readable paragraphs, structured comparison/feature tables where useful, visible breadcrumb navigation, and an FAQ section using native `<details>` / `<summary>`.
   - Add descriptive, keyword-relevant `alt` text on every image.
   - Build strong contextual internal links across navigation, homepage hub cards, category pills, related blog posts, related games, and footer links covering every page in the brief.
4. **JSON-LD Structured Data (Injected & Cleaned Up Per Route)**:
   - **Home**: `WebSite` (with `SearchAction` if search exists) + `Organization`.
   - **All inner pages**: `BreadcrumbList`.
   - **Landing pages with FAQs**: `FAQPage` matching the visible FAQ items.
   - **Blog detail (`/blogs/:slug/`)**: `BlogPosting` (`headline`, `description`, `image`, `datePublished`, `dateModified`, `author` from `blog.about_author.name`, `mainEntityOfPage`) **plus** render the backend's `faq_schema` JSON-LD script directly whenever `response.faq_schema` is non-null.
   - **Game detail (`/games/:slug/`)**: `VideoGame` / `SoftwareApplication` with `name`, `description`, `image`, `author` (`game.provider.name`), `genre` (`game.type.name`), and `url` (`game.seo.canonicalUrl`).

---

### 4. Backend API Integration Contracts

Integrate the following exact public endpoints from this project. Do not invent unsupported endpoints or rename query/response fields.

#### A. Site SEO & Analytics Settings
- **`GET /api/settings/seo.php`**
  - Response:
    ```json
    {
      "ok": true,
      "settings": {
        "website_name": "Site Name",
        "website_url": "https://yourdomain.com",
        "google_analytics_id": "G-XXXXXXXXXX",
        "google_tag_id": "GTM-XXXXXXX",
        "google_search_console_verification": "...",
        "ahrefs_site_verification": "...",
        "default_seo_title": "...",
        "default_meta_description": "...",
        "default_og_image": "/uploads/..."
      }
    }
    ```

#### B. Blog System (List, Categories, Detail, Engagement)
- **`GET /api/blog-post-list.php`**
  - Query params (all optional): `count` (1–100, default `10`), `page` (default `1`), `category` (category slug or ID; parent categories automatically include child categories).
  - Response:
    ```json
    {
      "ok": true,
      "blogs": [
        {
          "id": "...",
          "slug": "example-post",
          "title": "Post Title",
          "seoTitle": "SEO Title",
          "category": { "name": "Guides", "slug": "guides", "parent_name": "" },
          "tags": [{ "name": "Tips", "slug": "tips" }],
          "author": "Author Name",
          "writer": { "name": "...", "role_name": "...", "profile_image": "/uploads/..." },
          "excerpt": "Short summary...",
          "featuredImage": "/uploads/blogs/...",
          "publishedAt": 1730000000,
          "updatedAt": 1730000000,
          "views": 120,
          "likes": 15,
          "dislikes": 1,
          "readTime": "4 min read"
        }
      ],
      "pagination": { "total": 42, "count": 10, "page": 1, "category": "", "totalPages": 5 }
    }
    ```
- **`GET /api/blog-category-list.php`**
  - Response: `{ "ok": true, "categories": [{ "id": "...", "name": "...", "slug": "...", "parent_id": null, "parent_name": "", "description": "...", "postCount": 5 }], "total": 5 }`
- **`GET /api/blog.php?slug=<slug>`**
  - Returns 404 for unknown/draft/future-scheduled posts (show a clean 404 state with links back to `/blogs/`).
  - Response includes `ok`, `blog`, and `faq_schema`:
    - Key `blog` fields: `id`, `slug`, `title`, `seoTitle`, `focusKeyphrase`, `excerpt`, `content_html`, `featuredImage`, `blogUrl`, `category` (`{ name, slug, parent }`), `tags`, `author`, `about_author` (`{ name, role_name, profile_image, bio, socials: [{ platform, url, label }] }`), `publishedAt`, `updatedAt`, `readTime`, `views`, `likes`, `dislikes`, `countdown` (`{ enabled, target, title, end_text, html }`), `countdown_html`.
  - **Article Rendering Rules**:
    - Render `blog.content_html` (not raw Markdown) inside a styled `.blog-content` container supporting responsive tables, FAQ `<details>` accordions, callout quotes, CTA buttons, linked images (preserving `nofollow` attributes), and embedded slot demo blocks.
    - If `blog.countdown?.enabled` and `blog.countdown_html` are present, render the countdown banner (or live client timer synced to `blog.countdown.target`).
    - Render an **About the Author** card using `blog.about_author` (showing `profile_image`, `name`, `role_name`, `bio`, and `socials` links).
    - Inject `faq_schema` as `<script type="application/ld+json">` when non-null.
- **`POST /api/blog-engagement.php`**
  - JSON body: `{ "postId": "<blog.id>", "action": "view" | "like" | "dislike" }`
  - Response: `{ "ok": true, "ignored": false, "counts": { "views": 121, "likes": 16, "dislikes": 1 } }`
  - Fire `"view"` once per article visit (deduplicated per session); wire Like/Dislike buttons to update counts optimistically with the server response.

#### C. Games / Slots Catalogue, Signed Demo Iframe & Player Counter
- **`GET /game-api/slot-list.php`**
  - Query params (all optional): `count` (1–100, default `24`), `page` (default `1`), `random` (`1` for random picks), `search`, `provider` (slug), `type` / `types` (comma-separated slugs), `featured` (`1`), `progressive` (`1`), `upcoming` (`1`), `megaways` (`1`), `sort` (`name_asc` | `rtp_desc` | `release_desc` | `updated_desc`).
  - Response: `{ "ok": true, "slots": [{ "id", "apiId", "name", "slug", "gameUrl", "iframeUrl", "thumbnail", "shortDescription", "provider": { "name", "slug" }, "type": { "name", "slug" }, "themes", "rtp", "volatility", "featured", "progressive", "megaways", "release", "paylines", "minBet", "maxBet", "maxWinPerSpin", "updatedAt" }], "pagination": { "total", "count", "page", "totalPages" }, "filters": { ... } }`
  - If the Games plugin is disabled on the backend, `slots` returns `[]` — render a clean empty state without crashing.
- **`GET /game-api/provider-list.php`**
  - Query params (optional): `count` or `limit` (1–1000).
  - Response: `{ "ok": true, "providers": [{ "id", "apiId", "name", "slug", "thumbnail", "gameCount", "updatedAt" }], "total": 25 }`
- **`GET /game-api/game.php?slug=<slug>`**
  - Returns 404 if unavailable.
  - Response: `{ "ok": true, "game": { ...slot fields..., "content_html", "reels", "maxExposure", "orientation", "bonusBuy", "autoplay", "quickspin", "tumblingReels", "increasingMultipliers", "currencies", "languages", "markets", "uniquePlayers", "playerCountMetric": "unique_browsers_on_this_site", "slotsLaunchPlays": { "count", "metric": "plays", "source": "slotslaunch", "scope": "network", "syncedAt", "stale" }, "seo": { "title", "description", "canonicalUrl", "image" } } }`
  - Render `game.content_html` (sanitized HTML) for the game overview/guide. Display `slotsLaunchPlays.count` honestly as network plays (never label it "unique users").
- **`GET /api/slotlaunch-embed.php?id=<apiId>`** (or `?url=<iframeUrl>`)
  - Response: `{ "url": "https://slotslaunch.com/iframe/..." }`
  - Call when launching the interactive game demo iframe (clicking "Play Free Demo") so the server returns a fresh signed iframe URL; fall back to `game.iframeUrl` if already signed.
- **`POST /game-api/game-play.php`**
  - JSON body: `{ "slug": "<game.slug>", "visitor_id": "<persistent localStorage UUID (32–80 chars)>" }`
  - Call with `keepalive: true` **only when the visitor clicks to launch the demo** (never on page load). Swallow tracking errors so demo playback is never blocked.

#### D. Sports & Odds Layouts (Include When Site Has a Sports Section)
- **`GET /odds-api/sports.php`**
  - Lists enabled, active tournaments in enabled sports categories, including tournaments without a saved layout.
  - Optional query parameters include `category` (slug/ID), `sport` (key), and `view=layouts|categories`.
  - Response: `{ "ok": true, "categories": [{ "id", "name", "slug", "image_path", "tournaments": [{ "id", "title", "odds_sport_key", "layouts": [...] }] }], "layouts": [{ "id", "title", "sport", "columns_per_row", "embed_url", "embed_code", "api_url" }], "total_categories", "total_tournaments", "total_layouts" }`
- **`GET /odds-api/sports-layout.php?id=<layoutId>&sport=<sportKey>&columns=<1|2|3>`**
  - Returns projected cards (`ok`, `enabled`, `title`, `columns`, `title_blocks`, `records`, `sports`, `sport`, `updatedAt`) — or embed directly using a responsive `<iframe src="/odds-api/?iframe=<id>" loading="lazy">` with `embed_url` from `/odds-api/sports.php`.

#### E. Login, Register, Play Now & Promo Code Redirects + Click Tracking
- **`POST /api/playnow-click.php`**
  - Attach a lightweight click tracker helper to all **Login**, **Register / Sign Up**, **Play Now**, and **Promo Code** CTA buttons using `fetch('/api/playnow-click.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, keepalive: true, body: JSON.stringify({ pageUrl, pagePath, pageTitle, referrer, targetUrl, buttonText, buttonClass, buttonId, section, location }) })`.
  - Never block or delay link navigation if tracking fails.
- **Login, Register & Play Now Redirects (Env-Driven)**:
  - Do **not** build fake local auth forms or dummy user accounts. Every **Login** button/link and `/login` route tracks the click (`location: "login"`) and redirects to `VITE_LOGIN_URL` (falling back to `VITE_PLAYNOW_URL`).
  - Every **Register / Sign Up** button/link and `/register` (or `/signup`) route tracks the click (`location: "register"`) and redirects to `VITE_REGISTER_URL` (falling back to `VITE_PLAYNOW_URL`).
  - Every **Play Now** CTA and `/playnow` route tracks the click (`location: "playnow"`) and redirects to `VITE_PLAYNOW_URL`.
- **Promo Code Redirects (`/promo-code/:code`)**:
  - In production, this backend already serves `/promo-code/<CODE>` (`[A-Za-z0-9_-]{8,64}`) via `/promo-code.php` (managed in Admin → **Promo Links**), which logs the click, serves custom OG share tags, and redirects to the saved destination.
  - Any link in the UI pointing to `/promo-code/<code>` MUST use a plain full-page `<a href="/promo-code/<code>">` (not React Router `<Link>`) so the PHP redirect handler runs on production.
  - Also include a client-side fallback route `/promo-code/:code` (and `/bonus/:code`) for Google AI Studio preview or direct SPA fallback: validate `:code` (`^[A-Za-z0-9_-]{3,64}$`), fire non-blocking tracking to `POST /api/playnow-click.php` (`location: "promo-code"`, `section: code`), and redirect via `window.location.replace(...)` to `VITE_PROMO_REDIRECT_URL` with `{code}` replaced by `encodeURIComponent(code)` (falling back to `VITE_REGISTER_URL` or `VITE_PLAYNOW_URL`), rendering a brief "Redirecting..." state with a manual fallback `<a href="...">Continue</a>`.
  - If a page includes a promo code input/claim widget, submitting a code tracks the click and redirects cleanly (either via full-page navigation to `/promo-code/<code>` when matching an admin promo link or directly to the `VITE_PROMO_REDIRECT_URL` template).

#### F. Live Support Chat & Customer Tickets (Include When Site Has Support / Chat)
- **`GET /api/chat-auto-responses.php`**
  - Response: `{ "ok": true, "suggestions": [{ "id": "...", "label": "Claim bonus", "message": "Claim bonus" }] }` (render up to 5 clickable quick-reply chips in the chat widget).
- **`POST /api/chat-session.php`** (Realtime Token-Authenticated Flow)
  - Maintain a stable `client_id` per tab (`crypto.randomUUID()`) and store `sessionId` + `sessionToken` in `sessionStorage`.
  - Actions (JSON POST):
    1. Start: `{ "action": "start", "name": "Guest", "page_url": location.href, "client_id": clientId }` → returns `{ ok, sessionId, sessionToken, revision, version, messages, status: { agentOnline, playerOnline, waitingSince, aiPending, aiEnabled, supportName } }`.
    2. Send: `{ "action": "send", "session_id", "session_token", "message": text, "client_message_id": crypto.randomUUID(), "client_id": clientId }`.
    3. Poll (every 4s while chat open & visible, or use WebSocket `/chat-ws` with HTTP polling fallback): `{ "action": "poll", "session_id", "session_token", "version": lastVersion }`.
    4. Heartbeat (every 25s while visible; send `online: false` on `visibilitychange` hidden): `{ "action": "heartbeat", "session_id", "session_token", "client_id": clientId, "online": true }`.
    5. Disconnect (on `pagehide`): `{ "action": "disconnect", "session_id", "session_token", "client_id": clientId }`.
  - Safely render clickable HTTP(S) and Markdown links in messages (`[Label](/path)` or `https://...`) without `dangerouslySetInnerHTML` XSS risks.
- **`POST /api/customer-ticket.php`**
  - JSON body: `{ "full_name", "contact", "topic", "problem", "page_url": location.href }`
  - Response: `{ "ok": true, "emailSent": true, "warning": "..." }` — show confirmation whenever `ok === true` (even if `emailSent === false`).

---

### 5. Deliverables & Verification Checklist

Before finishing, ensure:
1. Every page listed in the **Project Brief** is built with original SEO copy targeting its exact keywords, unique `<title>` + `<meta description>` + canonical + JSON-LD + single `<h1>`, and respects `VITE_ROBOTS_INDEX` (`noindex, nofollow` when `false`, `index, follow` when `true`, in both `index.html`/`<SeoHead>` and built `robots.txt`).
2. All API calls go through `src/lib/api.ts`, match the exact endpoint paths/parameters/response fields above, and gracefully fall back to demo fixtures when previewed in Google AI Studio.
3. Blog detail pages render `blog.content_html`, `blog.about_author`, engagement buttons, and `faq_schema` JSON-LD.
4. Game catalog and detail pages support search/provider/type filters, signed demo launch via `/api/slotlaunch-embed.php`, and non-blocking play tracking via `/game-api/game-play.php`.
5. Login, Register, Play Now, and Promo Code buttons/routes redirect via `VITE_LOGIN_URL`, `VITE_REGISTER_URL`, `VITE_PLAYNOW_URL`, and `VITE_PROMO_REDIRECT_URL` (with full-page `<a href="/promo-code/<code>">` for server-managed promo links and fallback SPA redirect for preview) and fire non-blocking tracking to `/api/playnow-click.php`.
6. Mobile-first layout verified starting at `360px`–`430px` (zero horizontal overflow, 44px+ tap targets, sticky mobile header/nav, responsive tables & iframes) and scaling cleanly to desktop (`1280px+`), with zero TypeScript errors, zero broken routes, and zero exposed backend secrets.
```
