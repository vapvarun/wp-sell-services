# Wbcom AI Integration Standard (WP 7.0 AI Client + adapter fallback)

> **Owner decision 2026-12-02 supersedes the fallback rules below (sections 1, 2, 4.3, 4.7) for every
> new-family product** (BuddyNext, Jetonomy, MediaVerse, Learnomy, Listora, Career Board, Sell Services,
> Eventonomy, MediaShield, Gamification): use the WP 7.0 core AI client ONLY. Remove own provider adapters,
> own provider HTTP calls and per-plugin AI key settings. Below WP 7.0 or with no connector, AI features
> show a plain "Needs WordPress 7.0 and an AI provider in Settings > Connectors" state. Only exception: operations
> core cannot do yet (embeddings, speech-to-text) make one direct call reading the Connectors key, and move to core
> once the capability exists. Every product also ships executable Abilities API coverage and an AI screen with
> provider/model status, a Test connection button and the last failure. Cards filed per board in Bugs on 2026-12-02.
> **Audit twice before removing (owner, 2026-12-02):** nothing is removed or added until two independent audits
> (AI paths + core coverage proven on the bench + existing-site migration + below-7.0 surfaces + references; Abilities
> outcomes vs registered, each run via /wp-abilities/v1) agree and the final list is posted on the card. Then one release.
> **Model override allowed (owner, 2026-12-03):** WordPress has no model control (Connectors takes provider + key only),
> so a plugin may keep ONE optional Model override: a dropdown of the connected providers' text models (core registry
> `findProviderModelsMetadataForSupport`, kept 12 h), blank = let WordPress choose, passed via `using_model_preference()`.
> A saved model the provider no longer offers stays visible and marked; the Test button names the model that answered.
> Reference: Learnomy Pro 2.4.2 (`Extension::text_models()`). **AI off = off for everyone, admins included**; on +
> connected = admins may use it, other roles per the plugin's role setting; Test connection stays available to admins.

**Status:** Normative. Applies to every Wbcom plugin/theme that calls an LLM
(suggestions, summaries, moderation, spam, semantic features) or exposes
capabilities to AI agents.
**Version:** 1.0 (2026-06-18). Verified against WordPress 7.0 core AI Client
(`wp-includes/ai-client.php`, `wp-includes/php-ai-client/`). Reference seam:
Jetonomy Pro `includes/extensions/ai/class-ai-client.php`.

Single source of truth. Each AI-capable plugin keeps a synced copy at
`docs/standards/ai-integration.md` and a one-line pointer in its `CLAUDE.md`.

## 1. Why

WordPress 7.0 ships a **core AI Client** with provider connectors: the site
owner configures a provider + key **once** at the WP level, and any plugin can
make model calls through one maintained abstraction (`wp_ai_client_prompt()`),
including agentic tool-calling over the Abilities API.

But **most installs are not on 7.0** (our plugins require only WP 6.7+). So we
**keep both**: prefer the core AI Client when it is present and a provider is
configured; fall back to the plugin's own provider adapters everywhere else. The
goal is a plugin that uses core connectors where available without dropping AI
for the majority still on 6.7-6.9.

## 2. The model

- **One seam.** All model calls go through a single plugin client (e.g.
  `AI_Client::chat()` / `embed()`). Feature code never branches on provider or
  availability — the seam decides core-vs-fallback internally.
- **Core first, adapters fallback.** Inside the seam: try the WP 7.0 AI Client;
  on absence / no-provider / unsupported-operation / runtime error, fall back to
  the plugin's adapter chain.
- **Owner config wins on 7.0.** When core is present, use the owner's WP-level
  provider config; the per-plugin API key is only for the fallback path.
- **Expose via Abilities API.** Register plugin capabilities as abilities; pass
  them to the core client (`using_abilities()`) for tool-calling features.
- **Fail closed.** No path available -> a clear, user-visible "AI unavailable"
  state. Never fatal, never a blank result.

## 3. Verified core API (WP 7.0)

```php
wp_supports_ai(): bool                       // request-level gate (+ wp_supports_ai filter, WP_AI_SUPPORT)
wp_ai_client_prompt( $prompt ): WP_AI_Client_Prompt_Builder
// Builder (fluent): ->usingSystemInstruction(string) ->usingMaxTokens(int)
//   ->usingTemperature(float) ->usingModelPreference(...) ->usingProvider(string)
//   ->asJsonResponse(?array $schema)  // structured output
//   ->using_abilities(...$abilities)  // Abilities API tool-calling
//   ->generateTextResult(): GenerativeAiResult ->toText(): string
\WordPress\AiClient\AiClient::isConfigured( $providerIdOrClass ): bool
```

## 4. Rules (normative)

1. **MUST** route every model call through ONE plugin client seam. No `wp_remote_post`
   to a provider, and no `wp_ai_client_prompt()`, outside that seam.
2. **MUST** prefer the core AI Client when `wp_supports_ai()` and
   `function_exists('wp_ai_client_prompt')` and a provider is configured;
   attempt the call and fall back on any failure.
3. **MUST keep the plugin's own adapters** as the fallback for WP < 7.0, no
   configured core provider, or an operation core does not cover (e.g.
   embeddings today). Keep both — do not delete the adapters.
4. **MUST** request structured output via `asJsonResponse($schema)` (core) or the
   adapter's JSON mode (fallback) instead of parsing free text; keep a JSON-fence
   normaliser for provider variance.
5. **MUST** record provider + model + token usage per call on both paths (budget,
   rate-limit, analytics).
6. **MUST** fail closed: gate AI UI on the seam's `is_available()`; on total
   failure show a message and fire a `*_ai_all_providers_failed` style hook.
7. **SHOULD** use the owner's WP-level provider config on 7.0; keep the per-plugin
   key setting only for the fallback path, and label it "used when WordPress AI is
   unavailable."
8. **SHOULD** expose plugin capabilities through the Abilities API and pass them
   to the core client via `using_abilities()` for agentic features.

## 5. Canonical pattern — the seam

```php
public function chat( string $feature, array $messages, array $options = [], array $context = [] ): array {
    // (1) Prefer the WP 7.0 core AI Client.
    if ( function_exists( 'wp_ai_client_prompt' ) && wp_supports_ai() ) {
        try {
            [ $system, $user ] = $this->split_messages( $messages );
            $builder = wp_ai_client_prompt( $user )
                ->usingSystemInstruction( $system )
                ->usingMaxTokens( (int) ( $options['max_tokens'] ?? 1024 ) );
            if ( ! empty( $options['json_schema'] ) ) {
                $builder->asJsonResponse( $options['json_schema'] );
            }
            $result = $builder->generateTextResult();        // throws if no provider
            $text   = $result->toText();
            $this->tracker->record( $feature, 'wp-ai-client', /* model */ '', /* tokens */ 0 );
            return [ 'content' => $this->strip_json_fence( $text ), 'provider' => 'wp-ai-client' ];
        } catch ( \Throwable $e ) {
            // No provider configured / unsupported / runtime error -> fall through.
        }
    }
    // (2) Fallback: the plugin's own provider adapter chain (WP < 7.0 etc.).
    return $this->chat_via_adapters( $feature, $messages, $options, $context );
}

public function is_available(): bool {
    if ( function_exists( 'wp_ai_client_prompt' ) && wp_supports_ai()
        && class_exists( '\WordPress\AiClient\AiClient' )
        && \WordPress\AiClient\AiClient::isConfigured( $this->preferred_provider() ) ) {
        return true;
    }
    return $this->any_adapter_has_key();   // fallback path still works
}
```

## 6. Compliance checklist (audit)

- [ ] All model calls funnel through one seam (`chat()` / `embed()`); no provider
      `wp_remote_post` and no `wp_ai_client_prompt()` outside it.
- [ ] Seam prefers core (`wp_supports_ai()` + `function_exists('wp_ai_client_prompt')`)
      and falls back on failure.
- [ ] Plugin adapters retained for WP < 7.0 / no-core-provider / unsupported ops.
- [ ] Structured output via `asJsonResponse()` / adapter JSON mode, with a fence
      normaliser.
- [ ] Usage (provider/model/tokens) recorded on both paths.
- [ ] AI UI gated on `is_available()`; graceful fail-closed message on total failure.
- [ ] Per-plugin key labelled as the fallback; owner's WP-level config used on 7.0.
- [ ] Abilities registered; passed to the core client for agentic features.

## 7. Verification (test all three environments)

1. **WP 7.0, core provider configured** -> calls go through the core AI Client
   (`provider: wp-ai-client`).
2. **WP 7.0, no core provider** -> falls back to the plugin adapter (or fails
   closed if no key).
3. **WP < 7.0** -> uses the plugin adapter chain exactly as today.
4. **AI fully off** (`wp_supports_ai()` false, no key) -> UI shows the unavailable
   state; nothing fatal.

## 8. Reference + gaps

| Item | Status |
|---|---|
| Single seam (`AI_Client::chat()/embed()/is_available()`) | ✅ `jetonomy-pro/includes/extensions/ai/class-ai-client.php` |
| Provider adapters (anthropic/openai/custom) | ✅ `jetonomy-pro/includes/adapters/class-*-ai-adapter.php` |
| Abilities API registration | ✅ `jetonomy-pro/includes/class-abilities.php` |
| Usage tracking per call | ✅ `class-usage-tracker.php` |
| **Prefer core WP 7.0 AI Client in the seam** | ❌ **GAP — chat() is adapter-only; add the core-first branch (this standard's §5)** |
| Embeddings via core | ❌ not in core yet — keep `embed()` on adapters |

## 9. Adoption per plugin

1. Copy this file to `docs/standards/ai-integration.md`.
2. Add a one-line pointer in the plugin's `CLAUDE.md`.
3. Implement the §5 seam (core-first, adapters fallback) — keep both.
4. Verify all four §7 environments before release; wp-plugin-qa folds the §6
   checklist into its audit notes.

---

*Canonical file restored 2026-10-08 from the only surviving copy, `jetonomy-pro/docs/standards/ai-integration.md` (commit 1060136, 2026-06-18). It was missing from this machine and from claude-backup.*
