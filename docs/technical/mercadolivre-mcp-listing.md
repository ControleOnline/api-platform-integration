# Mercado Livre listing writes via MCP (api-platform-mcp#230)

`MercadoLivreMcpProvider` implements the write methods of `McpMercadoLivreProviderInterface` on the company's existing Mercado Livre connection (same seller tokens, no extra Mercado Livre app). Logic lives in `Service/MercadoLivre/MercadoLivreListingService`; `MercadoLivreService::mcp*` are thin wrappers.

| Method | Mercado Livre call | Semantics |
| --- | --- | --- |
| `mcpGetCategoryAttributes` | GET /categories/{id}/attributes | read |
| `mcpCreateItem` validate_only | POST /items/validate | nothing is published |
| `mcpCreateItem` | GET /users/{seller}/items/search?seller_sku= and ?sku= for every SKU, then POST /items, then PUT status=paused when pause_after_create | **No duplicates:** a SKU (seller_custom_field or SELLER_SKU attribute, item or variation) is required; an existing listing with that SKU refuses the creation and returns its id; a failed duplicate search refuses too (fail closed). Pause failure is reported as `warning` + `pause_error`. |
| `mcpUpdateItem` | PUT /items/{id} | only the given fields |
| `mcpUpdateItemDescription` | PUT /items/{id}/description?api_version=2 (POST when the item has none) | plain text |
| `mcpUpdateItemStatus` | PUT /items/{id} status (existing `updateItemStatus`, now also `closed`) | active/paused/closed |
| `mcpGetItemClips` | GET /marketplace/items/{id}/clips | Clips with moderation status per site; "no clips" 404 = success with empty list. |
| `mcpUploadItemClip` | GET /items/{id} (must be active), then POST /marketplace/items/{id}/clips/upload multipart `file` + `site_id` | MP4/MOV/MPEG/AVI checked locally (extension + magic bytes, max 280 MB); duration/resolution/moderation (24-48h) are Mercado Livre's. A 403 (PolicyAgent, measured for local Brazilian listings on other apps) returns the sanitized ML error plus the seller-panel upload path as `hint` — reconnecting does not fix it and no parallel ML app is used. |
| `mcpSyncItem` | existing `pushProductStock` | The listing must be linked (ExtraData MercadoLivre.id) to a local product of the company; its local stock is pushed with the usual rules (stock master, Full, status follows stock). Price is not pushed (no local->ML price sync exists). Not linked = `item_not_linked`, nothing sent. |

Errors are returned as `success:false`, `http_status`, `ml_error`, `message` and `causes[{code,type,message,references}]` only; credential-looking strings are redacted. Tests: `tests/Service/MercadoLivreListingServiceTest.php` (mocked client, runs in CI) and `MercadoLivreClientTest`.
