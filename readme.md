# AV-PvH AI Search

**Keep native WordPress search results, and add optional AI answers powered by Google Gemini.**

![WordPress](https://img.shields.io/badge/WordPress-7.1%2B-blue?logo=wordpress)
![PHP](https://img.shields.io/badge/PHP-8.4%2B-777BB4?logo=php)
![License](https://img.shields.io/badge/License-GPLv2-green)
![Version](https://img.shields.io/badge/Version-3.0.0-orange)

---

AV-PvH AI Search adds an AI layer to your existing WordPress search powered by Google Gemini AI. Visitors can keep using the standard WordPress search results page from your theme, including excerpts and surrounding context, and optionally continue their search with AI for a direct, contextual answer with source links.

AV-PvH AI Search started as a fork of [Geweb AI Search](https://github.com/mygeweb/geweb-ai-search) by Evgen Gavrilov (GPLv2) and grew into a broader AI search workspace with chats, prompts, document handling, and source-grounded answers. It is not affiliated with or supported by the original author.

## Features

- **AI-Powered Answers** — Uses Google Gemini File Search to find relevant content and generate natural-language answers
- **Conversation History** — Users can ask follow-up questions; the context is maintained across the session
- **Source Attribution** — Every AI answer includes links to the pages it was based on
- **Instant Autocomplete** — Traditional keyword search with live suggestions while typing
- **Automatic Indexing** — Posts are automatically uploaded to Gemini when published or updated
- **Bulk Library Generation** — Index all existing content with one click and a live progress indicator
- **Multiple AI Models** — Choose between Gemini 2.5 Flash, 2.5 Pro, and Gemini 3 models
- **Multiple Post Types** — Index any public post type: posts, pages, or custom post types
- **Secure API Key Storage** — API key is encrypted with libsodium before being stored in the database

## How It Works

1. The plugin converts your WordPress posts to Markdown format (with URL and title in frontmatter)
2. Each document is uploaded to a Google Gemini File Search Store
3. When a user submits a search query, Gemini searches the indexed documents and generates an answer
4. Visitors can optionally open the AI assistant from the search form and get an answer with source links

## Requirements

- PHP 8.4 or higher
- WordPress 7.1 or higher
- Google Gemini API key — free at [aistudio.google.com](https://aistudio.google.com/app/apikey)

## Installation

### Manual

1. Download the ZIP from [GitHub releases](https://github.com/grmt/avpvh-ai-search/releases)
2. Go to **Plugins → Add New → Upload Plugin**
3. Select the ZIP and click **Install Now**
4. Activate the plugin

### Switching from Geweb AI Search

This plugin uses the same settings, index, chats and database tables as Geweb AI Search, so nothing has to be migrated.

1. Deactivate Geweb AI Search. Do **not** click "Delete": its uninstaller removes the Gemini API key and the index settings.
2. Remove the `wp-content/plugins/geweb-ai-search` folder from the server (for example with SFTP or WP-CLI `rm`), not via the Plugins screen.
3. Install and activate AV-PvH AI Search.
4. Pages with `[geweb_ai_search]` keep working; new pages use `[avpvh_ai_search]`.

## Configuration

1. Go to **Settings → AV-PvH AI Search**
2. Enter your Google Gemini API key
3. Select the AI model (`gemini-flash-recommended (3.7)` selects `gemini-3.7-flash`; Google's moving `gemini-flash-latest (3.5)` alias currently selects Gemini 3.5 Flash)
4. Choose which post types to index
5. Click **Save Settings** — a Gemini File Search Store will be created automatically
6. Click **Generate Library** to index all existing published content

For Markdown review and failed-file recovery, see [Reviewing and retrying failed document parsing](docs/failed-document-parsing.md).

An optional `GEWEB_AISEARCH_ENCRYPTION_KEY` constant in `wp-config.php`, or an environment variable with the same name, supplies the base64-encoded 32-byte encryption key. The constant takes precedence. For an existing installation, copy the current `geweb_aisearch_encryption_key` option value into that configuration, verify the saved credentials still work, then remove the database key option. A different key requires re-entering all saved credentials, including workspace keys. Keep the configured key available for uninstall cleanup.

The search and AI chat are for logged-in members only; visitors get "Log in to use the search." Once workspaces exist, a user needs to be added to a workspace by an administrator (AV-PvH AI Search → Workspaces); nobody becomes a member automatically. Signed-in users other than administrators may start five AI chats per minute and 60 per hour, with at most two answers running at once, and make up to 120 search requests per minute. A daily cleanup removes expired records and storage left from the former guest mode.

Chats are personal. In the chat list, a member can share a chat with any group (workspace) they belong to; the chat then appears under "Shared with my groups" for the other members of that group. Opening a shared chat shows it as a new chat of your own: a question you ask continues your copy, never the owner's chat. Unsharing or deleting a chat removes it for the group at once.

Search without AI: the search box in the AI workspace (open the search panel with its 🔎) searches passages from the indexed pages and documents in Meilisearch, index `avpvh_passages`, and shows each match with its document or page, the section it is in, and the matching words marked. Next to the search box, "Similar words" (the default) also finds typos and longer words that start with the term, "Whole words" finds only those words, and "Exact phrase" finds the words together in that order; a match in a section heading is marked too. A page link opens the page with every match marked, scrolls to the first and offers previous / next; a document link opens the PDF searching for the term (in viewers that support `#search=`, such as Firefox). Only passages from pages the user may read are shown (workspace pages only to their members). It uses the same Meilisearch settings as the chat archive; the search key needs access to `avpvh_passages`. The index follows page and document indexing; build it once with "Rebuild search index" on the Files tab. Indexing needs a key with the rights to add and delete documents, create and delete the `avpvh_passages` and `rsp_chats` indexes, change their settings and read their stats and tasks (option `meili_admin_key`, or the master key in `/run/secrets/meilisearch_master_key`). Without a reachable Meilisearch the panel shows ordinary WordPress results. Searching there does not ask the AI; the site's own search box still opens the AI page with the question, and the results panel opens next to the answer.

Own Gemini keys: members ask the AI with their own Gemini API key, so their questions are billed to them and not to the site. In the workspace toolbar, 🔑 "Your Gemini key" saves a key (checked with Google first, stored encrypted in the user's meta, never shown again except its last four characters) or removes it. With their own key, an answer is built from the shared Meilisearch passage index instead of the site's Gemini store: the plugin searches `avpvh_passages` for the question's words (only passages the user may read, at most ten and about 6,000 words), sends them with the question to Gemini with the user's key, and keeps only the sources that were among those passages. Without a key, a member can still search, open chats and sources, and gets a hint to add a key when asking. Administrators without a key of their own use the site's key and store. "Let members without their own key ask the AI with the site's key" (General tab, per workspace, off by default) lets members without a key use the site's key and store instead; then the site pays for their questions. When Google refuses a user's key or their quota is used up, the user is told so; failures of a user's key do not change the site's model status.

Shared group keys: group admins can pay for the AI answers of others. On "Manage shared keys and usage" (in 🔑 "Your Gemini key", only for group admins) an admin adds a Gemini key to one of their groups and makes it available to that group or any group below it (which includes everything further down), or to single members of those groups. Members ask a group for access in the same panel; an admin of that group, or of a group above it, approves with one of their keys or rejects. Each user uses exactly one key: under "Key for your AI answers" they pick their own key or one of the shared keys that reach them; without a pick their own key is used, or the only shared key there is. Shared keys answer from the shared passage index, like own keys. Every chat answer and letter made with a shared key is recorded (key, member, model, input and output tokens including thinking, estimated cost) in the table `geweb_ai_key_usage`; the page shows the last 30 days per key and member, only for the keys of groups the admin manages. Requests with a user's own key are not recorded. The group tree comes from AV-PvH Members in tenant mode (`wp-content/avpvh-tenant.php`): the site's tenant and its ancestors from the directory, each with its admin group, members through the tenant's member group, and the site's workspaces below the site's tenant. Without AV-PvH Members the tree is flat: the workspaces, with workspace admins as group admins. WordPress administrators manage every group. Keys are stored encrypted (option `geweb_aisearch_shared_keys`) and never leave the server.

Letters from chats: in the chat list, "Write a letter" lets a member select their own chats and chats shared with their groups, and describe the document they need (for example "Write a letter to the trustee about the outstanding claims"). The AI writes it from those chats and the document passages behind their answers, citing them as [1], [2] …, and publishes it as a page in the chosen group's workspace, with the cited passages as references. On that page, "E-mail with documents" downloads a draft (.eml) that opens in Outlook, Apple Mail or Thunderbird with the cited files attached (up to 20 MB; larger files stay links), "Word document" downloads a .docx with clickable citations and references, and "PDF (print)" prints the page or saves it as PDF.

Pages that belong to a workspace are for that workspace's members: other users and visitors get "not found" on the website, in lists and search, and through the REST API. Administrators see all pages.

In the chat archive, "internal" chats are readable by every logged-in user and "private" chats only by users who may read private posts and pages.

The chat archive reads the Meilisearch URL from a `GEWEB_MEILISEARCH_URL` constant or environment variable, falling back to the `fav_settings` / `meili_search_url` options; it must be a plain `http(s)` URL. Searches need a `meili_search_key` option with a search-only key: the master key is used for indexing only, and only with a URL pinned through `GEWEB_MEILISEARCH_URL` or a host on the internal network (such as a Docker service name).

## Customization

### Modify AI Behavior
```php
// Customize AI system instruction
add_filter('geweb_aisearch_gemini_system_instruction', function($instruction) {
    return $instruction . "\nAlways respond in a friendly, conversational tone.";
});

// Limit available models in settings
add_filter('geweb_aisearch_gemini_models', function($models) {
    return ['gemini-3.7-flash', 'gemini-3.5-flash-lite', 'gemini-3.6-flash', 'gemini-3.5-flash'];
});
```

### Translate Interface Texts
```php
// Customize search placeholder
add_filter('geweb_aisearch_search_placeholder', function($text) {
    return 'What would you like to know?';
});

// Customize "Ask AI" button text
add_filter('geweb_aisearch_ask_ai_button_text', function($text) {
    return 'Ask Pythia';
});

// Customize AI modal title
add_filter('geweb_aisearch_ai_modal_title', function($text) {
    return 'Oracle Pythia';
});

// Customize AI textarea placeholder
add_filter('geweb_aisearch_ai_textarea_placeholder', function($text) {
    return 'Write your detailed question to Pythia';
});
```

### Available Filters

**AI Behavior:**
- `geweb_aisearch_gemini_system_instruction` - Modify AI prompt/behavior
- `geweb_aisearch_gemini_models` - Customize available model list in settings

**Interface Texts:**
- `geweb_aisearch_search_placeholder` - Main search input placeholder
- `geweb_aisearch_ask_ai_button_text` - "Ask AI" button label
- `geweb_aisearch_ai_modal_title` - AI chat modal header
- `geweb_aisearch_ai_textarea_placeholder` - AI question textarea placeholder

## Third-Party Services

This plugin connects to the **Google Gemini API** to index your content and answer user queries.

- API endpoint: https://generativelanguage.googleapis.com/
- [Terms of Service](https://ai.google.dev/gemini-api/terms)
- [Privacy Policy](https://policies.google.com/privacy)

**Data sent to Google:**
- Your post content (title and body), converted to Markdown, is uploaded to Gemini for indexing
- User search queries are sent to Gemini to generate answers
- With a user's own Gemini key, their question and the matching passages from the site are sent to Google with that key

## Third-Party Libraries

This plugin bundles [league/html-to-markdown](https://github.com/thephpleague/html-to-markdown) (MIT License) — used to convert WordPress post HTML to Markdown for AI indexing.

## Changelog

### 2.1.4.33
- Updated: Default Gemini model to Google's latest and most capable Flash model, `gemini-3.7-flash`
- Added: Clear model recommendations and moving-alias guidance in settings
- Added: `gemini-3.5-flash-lite` for high-volume, lower-cost processing

### 2.1.3
- Improved: Modal overlay background opacity
- Added: Filters for customizing interface text labels
- Updated: Model gemini-3-pro-preview → gemini-3.1-pro-preview
- Updated: Default Gemini model to gemini-3.5-flash and kept Pro on gemini-3.1-pro-preview

### 2.1.2
- Improved: AI response display and formatting

### 2.1.1
- Fixed: Changed method visibility from private to public for better extensibility

### 2.1.0
- Added: AI Indexed status column in post list for enabled post types
- Added: Re-upload button to manually re-index individual posts

### 2.0.0
- Complete rewrite with modern architecture
- PSR-4 namespace support
- WordPress HTTP API instead of cURL
- Gemini 3 models support with structured JSON responses
- API key encryption with libsodium
- Auto document sync on save/delete
- Conversation history support

## License

GPLv2 or later — see [LICENSE](LICENSE)
