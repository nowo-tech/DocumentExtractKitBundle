# Document Extract Kit Bundle demos

| Demo | Symfony | PHP | URL |
|---|---|---|---|
| `symfony8` | 8.2 | 8.5 | http://localhost:8271 |

```bash
make up-symfony8      # prints "Demo started at: http://localhost:8271"
make setup-symfony8   # composer install + database schema
make down-symfony8
```

- FrankenPHP **worker mode** by default (`FRANKENPHP_MODE=worker`: kernel kept alive, not reset between requests);
  `classic` in `.env` + recreate.
- Pages use **UiKit**'s demo platform layout and default theme (REQ-DEMO-014: no CSS framework, no CDN); the login and
  the bundle's upload / review / decision forms are **FormKit** forms (REQ-DEMO-015).
- The bundle's review pages are mounted at `/documents`: upload a sample (`symfony8/public/samples`: Norma 43,
  CAMT.053, OFX), open the review page, correct, approve or reject, export the approved statements as JSON. Sign in as
  `admin` (reviews, approves, exports) or `clerk` (uploads and views only), password `demo`.
- The image ships `poppler-utils` (pdftotext, pdftoppm) and `tesseract-ocr` with Spanish and English data for the
  local engines; Claude is off (`engines.anthropic.enabled: false`, `remote.enabled: false`). A demo scanner
  (`App\Scanner\EicarScanner`) refuses files holding the EICAR test string instead of clamd.
- The port is bound to 127.0.0.1. MySQL 8.4 runs on the private Compose network (passwordless root, no published port).
- `make demo-smoke` from the repository root boots each demo in turn and expects HTTP 200 (REQ-TEST-011);
  `make test-e2e` runs the Playwright suite against the running demo (REQ-DEMO-013).

See [DEMO-FRANKENPHP.md](../docs/DEMO-FRANKENPHP.md).
