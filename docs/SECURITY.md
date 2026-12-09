# Missivus — security review

Review performed 2026-08-17 against the v0.1.1 tree, after the first live deployment. Finding 12 was
added on 2026-08-18, from an external report against v0.1.3. Findings 13 and 14 were added on
2026-12-08, from the compatibility test against Matomo 6.0.0. Finding 15 was added on 2026-12-09, from
a code reading during the WordPress 0.1.3 release.

Scope, as commissioned: the Graph transport, the settings model, the `Missivus.sendTestEmail` API
method, and the Vue component — audited for **secret leakage** through logs, API responses, HTML
source and the browser console; **authentication and authorisation** on the API method;
**CSRF** on the test call; **input validation** on every setting; and whether **Graph error bodies**
can reach anyone but a superuser.

Everything marked *(verified)* was checked against Matomo's own source at
`matomo-org/matomo@5.x-dev`, not recalled. Nothing in this document contains a credential.

---

## Summary

| # | Finding | Severity | Status |
| --- | --- | --- | --- |
| 1 | A base-URL override could aim the client secret at any host, over plain HTTP | Medium | **Fixed** |
| 2 | A network failure mid-upload escaped as an unhandled exception, carrying a pre-authenticated upload URL | Low–Medium | **Fixed** |
| 3 | No input validation on any setting | Low | **Fixed** |
| 4 | `sendTestEmail` accepted any string as a recipient, and was reachable by GET | Low | **Fixed** |
| 5 | Secrets in HTML source / JS console | — | Verified clean |
| 6 | CSRF on the test call | — | Verified protected, plus a second lock added |
| 7 | `token_auth` and superuser gating; Graph error bodies | — | Verified correct |
| 8 | Secret redaction in logs and exceptions | — | Verified correct |
| 9 | The Graph access token is cached in Matomo's file-backed cache | Low | **Accepted, documented** |
| 10 | A superuser can send test mail to any address, unthrottled | Low | **Accepted, documented** |
| 11 | A DB-stored client secret is stored in plaintext in the `option` table | Low | **Mitigated, not eliminated** |
| 12 | Endpoint override URLs were echoed verbatim into validation errors, logs and the test-email response | Low | **Fixed** |
| 13 | A failed send showed Microsoft's error, with the tenant ID, to visitors and regular users | Low–Medium | **Fixed** |
| 14 | Error bodies were cut to length before redaction, so part of a secret could survive the cut | Low | **Fixed** |
| 15 | Matomo followed redirects, repeating the client secret or the access token to the host a redirect named | Low–Medium | **Fixed** |

---

## Fixed

### 1. A base-URL override could aim credentials at any host — Medium

`graph_base_url` and `login_base_url` are overridable from `[Missivus]` in `config.ini.php` or from
`MISSIVUS_*` environment variables, so that sovereign clouds and the test suite work. Neither value
was validated. `login_base_url = "http://attacker.example"` would have sent the client secret, in a
form-encoded body, in clear text, to that host — and `graph_base_url` would have done the same with
a live bearer token.

Writing `config.ini.php` already implies owning the installation, so this is not a privilege
escalation on its own. It matters because the environment-variable tier can be set by anything that
can influence the PHP process environment, which is a wider set than "can edit Matomo's config", and
because a typo (`http` for `https`) silently downgraded the credential to clear text with no
warning.

**Fix.** New `Solvetus\Missivus\Endpoint::normalise()`, applied in the `TokenProvider` and
`GraphMailer` constructors — the two places a base URL turns into a request. Anything that is not a
bare `https` origin (no `http`, no embedded credentials, no query string, no malformed host) throws
a `GraphException` *before* any request is built. Because the constructors run inside
`GraphTransport::deliver()`, the refusal follows the normal failure policy: logged at error level,
and either surfaced or handed to the fallback. Fourteen tests in `tests/Unit/EndpointTest.php`,
including two that assert nothing left the process.

The refusal message itself later turned out to repeat the rejected URL verbatim; see finding 12.

### 2. A mid-upload network failure escaped unhandled and named the upload URL — Low–Medium

In the large-attachment path, `GraphMailer::uploadLargeAttachment()` called `$this->http->put()`
directly. Every other call site wraps the HTTP adapter, which throws `\RuntimeException` on a
transport failure, and converts it into a redacted `GraphException`. This one did not, with two
consequences:

* `GraphTransport::send()` catches `GraphException`. A `RuntimeException` sailed past it, so the
  "fall back to Matomo's own transport" setting was silently skipped for that failure mode, and the
  operator got an unhandled exception instead of a logged, classified failure.
* The exception message from `Piwik\Http` can contain the URL being fetched. That URL is the Graph
  **upload session URL**, which is pre-authenticated: anyone holding it can write to that draft
  message without a token. It would have landed in the Matomo log in clear.

**Fix.** A `GraphMailer::put()` wrapper mirroring the existing `post()` one: it converts the
transport failure into a `GraphException` and masks the upload URL out of the message. `Redactor`
also now blanks a `"uploadUrl": "…"` field in any JSON body it is given, so an echoed Graph response
cannot reintroduce it. Covered by `testATransportFailureWhileUploadingIsAGraphFailureAndKeepsTheUploadUrlOut`
and `testAnUploadUrlIsBlankedBecauseItIsItselfACredential`.

### 3. No input validation on any setting — Low

Every field accepted any string. The tenant ID goes into a URL path, the sender mailbox goes into a
URL path *and* becomes the `From` on every email Matomo sends, and the certificate path is opened
from disk. `rawurlencode()` was already doing the injection-prevention work at the point of use, so
this was not exploitable — but a garbage value failed later, at Microsoft, as an opaque `AADSTS…`
code, which is a bad way to learn you pasted the Secret ID instead of the Secret Value.

**Fix.** `FieldConfig::$validate` on every field that takes one *(verified: `core/Settings/FieldConfig.php`
documents this closure)*:

| Setting | Rule |
| --- | --- |
| `tenantId` | GUID, or a DNS domain (`contoso.onmicrosoft.com`) |
| `clientId` | GUID |
| `senderMailbox` | `Piwik::isValidEmailString()` |
| `certificatePath` | absolute path, no NUL byte, and readable right now |
| `clientSecret`, `certificatePassphrase` | ≤ 1024 bytes, no whitespace or control characters — which is always a copy-paste accident, and one that is miserable to diagnose because nothing is allowed to print the value back |

Emptiness is never an error: the plugin's master switch is off by default precisely so a half-filled
settings page is a legitimate state.

### 4. `sendTestEmail` took any recipient, and answered a GET — Low

`$to` was passed to `Mail::addTo()` after nothing more than a `trim()`, and the method — like every
Matomo API method — answered a GET as readily as a POST.

**Fix.** The recipient is now rejected unless `Piwik::isValidEmailString()` accepts it, and the
method refuses anything but an HTTP POST when not running under the console. The Vue component now
uses `AjaxHelper.post()` with the recipient in the request body rather than the query string, so the
address also stops appearing in web-server access logs. See finding 6 for why the POST rule is a
second lock rather than the first one.

---

### 12. Endpoint override URLs — Low

*Reported by [@textagroup](https://github.com/textagroup) (Kirk Mayo) as
[issue #1](https://github.com/Missivus/missivus-matomo/issues/1), fixed in v0.1.4.*

Finding 1 added `Endpoint::normalise()` and, in doing so, introduced this one: every refusal it
raised ended with `: ' . $url`, the operator's configured value repeated back verbatim. The
exception then travelled the ordinary failure path — `GraphTransport::handleFailure()` logged
`$e->getMessage()` at error level, and `API::sendTestEmail()` returned it to the superuser's
browser — with no final redaction pass on either.

A base URL is not supposed to hold a credential, but the values that get *refused* are exactly the
ones typed in wrongly. `MISSIVUS_GRAPH_BASE_URL=https://user:password@host` or
`…?access_token=…` would have been rejected correctly and then written, in full, into Matomo's log
and onto the settings page. Rated Low rather than higher because reaching it needs a
misconfiguration the operator authored themselves, and because both readers of the result — the log
file and the superuser screen — are already trusted surfaces; it is nevertheless a credential
crossing a boundary it never needed to cross.

**Fix**, in three layers, none of which relies on the other two:

1. **`Endpoint` no longer assembles what it must not print.** The URL is parsed first, the host is
   charset-checked before anything is echoed, and every message is built from a single
   `describe()` helper that emits scheme, host, port and path — *only*. Userinfo, query string and
   fragment are never concatenated into a message at all, so there is nothing to forget to mask. A
   string too malformed to parse is not repeated at all, on the grounds that if it has no
   structure, no part of it can be called safe: it gets `is not a valid endpoint URL: expected
   scheme://host`. An invalid host name is likewise named as a reason, not a value.
2. **`Redactor` learned URL shapes.** Alongside the existing bearer / `client_secret` /
   `uploadUrl` / JWT patterns it now blanks credentials inside a URL (anchored on `://`, so an
   ordinary mailbox address is left alone), any `name=value` whose name is on the
   `Redactor::SECRET_PARAMS` list — `access_token`, `client_secret`, `code`, `password`,
   `signature`, `sas` and the rest — in a query string or a form body alike, and the fragment of
   any URL.
3. **`GraphTransport` applies that pass to everything on its way out.** One `redact()` method,
   used on every line it logs and on every exception it rethrows
   (`GraphException::redactedWith()`, which reconstructs the failure from redacted parts and
   deliberately does not chain the original as `previous`, so a handler that prints the whole chain
   cannot print what was removed). `API::sendTestEmail()` calls the same method on the message it
   returns to the browser.

Eleven tests hold it: `EndpointTest` asserts that userinfo, `access_token` / `client_secret` /
`code` query parameters, fragments, an unparseable value and an invalid host name are all absent
from the exception; `RedactorTest` covers each new pattern and asserts that
`noreply@example.com` and a Graph `/users/{mailbox}/sendMail` URL are *not* mangled; and
`GraphTransportTest` drives a poisoned `graph_base_url` and `login_base_url` through the real
failure path, asserting the secret appears in neither the exception, nor the log, nor the string
the API method would return.

---

### 13. Microsoft's error details reached visitors — Low–Medium

*Fixed in v0.1.7 and v1.0.1.*

No secret was exposed; redaction held throughout. But a redacted error is still not a public one. It
names the tenant, can name the application and the mailbox, and carries Microsoft's trace IDs. It got
out in two ways:

1. **The exception.** Matomo prints whatever its mail transport throws: to an anonymous visitor on
   the password-reset page, and to a regular user who sends a report.
2. **The log.** Matomo's default log writer, `screen`, turns a log line into a notification in the
   session of whoever made the request. After a failed password reset, an anonymous visitor who then
   opened a public dashboard saw the tenant ID and the sender mailbox. The forced-From warning,
   which names the mailbox, could appear even when the email was sent.

**Fix.**

1. `GraphTransport::send()` throws `GraphException::toPublic()`: a generic sentence and a random
   reference, with no status, no response body and no `previous`. This applies to superusers too.
   Matomo runs a good deal of code as superuser on behalf of people who are not, so a role check
   there could be wrong. The detail goes to the log under the same reference, and stays in the
   `sendTestEmail` result (finding 7).
2. `Adapter\MatomoLogger` marks every line `ignoreInScreenWriter`. Where `screen` is the only writer,
   Matomo keeps no log at all, so errors also go to the PHP error log.

### 14. Error bodies were cut before they were redacted — Low

*Fixed in v0.1.7 and v1.0.1.*

`Redactor::redactBody()` trimmed a response to 2,000 bytes and then redacted it. A secret or token
lying across the cut lost its tail, and the part that was left no longer matched anything. Microsoft
would have had to echo a credential at exactly that position, and no case is known. It now redacts
first.

### 15. Redirects were followed with credentials — Low–Medium

*Fixed in v0.1.8 and v1.0.2.*

`Adapter\MatomoHttpClient` sent every request through `Piwik\Http::sendHttpRequestBy()`. In every
released Matomo (read in 5.0.0, 5.14.3 and 6.0.0) that follows redirects on all three of its
transports: curl with `CURLOPT_FOLLOWLOCATION` and up to five hops, fopen with PHP's default
`follow_location`, and the socket transport by calling itself with the same method, body and
headers. Passing `followDepth = 0` changed nothing.

What reached the host a redirect named was measured with the gate below against the unchanged
adapter, on Matomo 5.14.3 and PHP 8.3 (`RED-2` in the 2026-12 test run):

- **curl and fopen**, the transports almost every Matomo uses: a 307 or 308 from the token endpoint
  repeated the client secret, and from Graph the request body (the message, up to a 3.2 MB upload
  chunk). curl (7.83 and later) and PHP's fopen wrapper dropped the `Authorization` header when
  the host changed, so the bearer token stayed behind. A 301, 302 or 303 was followed without a body.
- **socket**, which Matomo uses only when PHP has neither curl nor `allow_url_fopen`: any 3xx
  repeated the request whole, so the token endpoint gave away the client secret and every Graph
  request the bearer token.

Microsoft does not redirect these requests and they go over verified TLS, so this needed a
compromised or misconfigured endpoint, proxy or base-URL override.

**Fix.** Missivus now makes its curl and fopen requests itself, with redirects off, https only, and
Matomo's own proxy and CA settings. The socket transport, which only Matomo implements, is called
with its redirect budget spent, so a redirect it would follow throws before it connects; a PUT over
it is refused, because it would arrive without its body. On every transport a 3xx is a failed send.
The log names the host and the status, never the redirect target. Matomo's own switch for this
(`$followRedirects`, matomo-org/matomo#25723) is not in a release yet.

`tests/Integration/RedirectGateTest` runs on every Matomo and PHP in CI: two TLS hosts on the
loopback interface, host A redirecting each step of a send (token, sendMail, draft, upload session,
upload, draft send) with 301, 302, 303, 307 and 308, with and without a `Location`, to host B, on
curl, fopen and socket. Host B receives nothing in all 96 sends, and no secret, token or upload URL
reaches the message or the log.

---

## Verified clean

### 5. Secrets in the HTML source, the API response, or the JS console

`clientSecret` and `certificatePassphrase` are declared `FieldConfig::UI_CONTROL_PASSWORD`. Matomo
serialises system settings for the browser through `SettingsMetadata::formatSettings()`, which
replaces the value of any password-controlled field with the literal `******` *(verified:
`plugins/CorePluginsAdmin/SettingsMetadata.php` — the placeholder is substituted on the way out, and
a submitted value equal to the placeholder is skipped on the way back in, so a save does not blank
the stored secret)*. So the real value never reaches the page, the DOM, the JSON response, or
anything the console can read.

Two plugin-side guards sit behind that, so the property does not depend on core alone:

* When a key is overridden in `config.ini.php` or the environment, `SystemSettings` renders the field
  disabled and installs a `transform` that returns the previously stored value — a save from the UI
  cannot copy a file-managed secret into the database.
* `Auth\Credentials` neuters `__toString()` and `__debugInfo()`, so a `var_dump`, a `print_r`, or a
  stack trace (PHP puts constructor arguments in traces) renders `credential=redacted`.

The Vue component itself never handles a secret: it sends a recipient address and renders a status
string.

### 6. CSRF on `Missivus.sendTestEmail`

Matomo does not authenticate `module=API` requests from the session cookie. `FrontController::makeSessionAuthenticator()`
returns `null` when the module is `API` and the action is absent or `index` *(verified,
`core/FrontController.php`)*, so an API call must present a `token_auth`. The UI supplies it from
`Matomo.token_auth`, a value printed into the page and readable only by same-origin script
*(verified, `plugins/CoreHome/vue/src/AjaxHelper/AjaxHelper.ts` — every API request gets
`token_auth` plus `force_api_session=1` as POST fields)*. An attacker's page can make the browser
issue the request, but cannot read the token, so the call arrives unauthenticated and dies at
`Piwik::checkUserHasSuperUserAccess()`.

That is the real protection and it is core's, not ours. The POST-only rule added in finding 4 is
defence in depth: sending mail is a state change, and a state change should not be reachable by a
URL that a browser can be talked into visiting — an `<img src>` or a stray link. Note that every
`AjaxHelper` request is already an HTTP POST *(verified, `buildAjaxCall()` sets `type: 'POST'`)*, so
the rule costs the UI nothing.

### 7. `token_auth`, superuser gating, and who sees a Graph error body

Both API methods — `sendTestEmail` and the new `getTestEmailStatus` — call
`Piwik::checkUserHasSuperUserAccess()` as their first statement. They are reachable over `token_auth`
like any Matomo API method, and that token must belong to a superuser.

The Graph error body is deliberately returned to the caller, because it is the single most useful
thing for diagnosing a broken app registration — and it is returned *only* from behind that
superuser check. It is redacted first (finding 8). The same string is written to Matomo's log at
error level, which is a filesystem-level disclosure to whoever can already read the server's logs.

`getTestEmailStatus` returns a configuration *problem description* ("missing sender mailbox",
"Missivus is switched off"). It names no value, and it too is superuser-only.

### 8. Redaction on the way to a log or an exception

Every string Missivus logs or puts in an exception passes through `Redactor` first, which works in
two layers: the literal secrets we hold are blanked wherever they appear — which catches a server
echoing a submitted value back at us — and shape matching blanks `access_token` / `client_secret` /
`client_assertion` / `uploadUrl` JSON fields, secret-looking `name=value` parameters, credentials
and fragments inside a URL, `Bearer` headers, and bare JWTs, which catches values we were never
given. The one exemption is the numeric AADSTS code in Microsoft's own `/error?code=` link, which is
public documentation. A `preg_replace` failure (a huge body hitting the
backtrack limit) returns the mask rather than the input: it fails closed. Bodies are redacted first
and then truncated at 2 KB.

`Adapter\MatomoLogger` passes the message as a PSR-3 context value rather than interpolating it, so
a brace inside a Graph error body cannot be mistaken for a placeholder.

The tests in `RedactorTest` hold this, including one where an Entra error deliberately echoes
our own secret back, and one that asserts an ordinary mailbox address is *not* mistaken for URL
credentials.

The URL layers were added in v0.1.4; before that the redactor was correct about everything it was
given, but `GraphTransport` did not put every outbound string through it. See finding 12.

---

## Accepted, and not fully fixed

### 9. The access token is cached in Matomo's cache backend

`Adapter\MatomoTokenCache` stores the Graph bearer token in `Piwik\Cache::getLazyCache()`, which is
by default a file-backed cache under Matomo's `tmp/` directory. Anyone who can read files as the web
server user can read a live token, and that token can send mail as the shared mailbox until it
expires.

Not fixed, and here is the reasoning rather than a shrug: the alternative stores are the `option`
table (same exposure, different medium, plus it survives longer) or no cache at all (a token
round-trip to Microsoft on every single email, which is worse for both reliability and rate limits).
The mitigations that do apply are real — the token lives at most 55 minutes, it is scoped by the
Exchange application access policy to one mailbox, and Matomo's `tmp/` is not web-readable in a
correct install. **Anyone who can read that directory can already read `config/config.ini.php`,
which may hold the client secret itself**, so the token is not the weakest link in that scenario.

Operator action: keep `tmp/` unreadable to other users on the host (`chmod 750`, owned by the web
server user), which Matomo's own System Check already asks for.

### 10. Test emails are unthrottled

A superuser can click **Send test email** repeatedly, to any address, and each click sends a message
from the shared mailbox. The subject and body are fixed, the recipient is the only attacker-supplied
part, and the actor must already be a superuser — who could in any case reconfigure Matomo's mail
settings outright. It is therefore a nuisance vector, not a privilege one, and no rate limit was
added. Exchange Online's own outbound throttling is the backstop. Worth revisiting if the plugin ever
gains a non-superuser path to sending.

### 11. A client secret stored in the database is stored in clear

If the operator enters the client secret in the settings page rather than in `config.ini.php` or the
environment, it is stored in Matomo's `option` table as plain text. Matomo's settings storage offers
no at-rest encryption, and inventing one here would be a false comfort: the key would have to live
next to the data.

Mitigated rather than eliminated: the `[Missivus]` config-file and `MISSIVUS_*` environment tiers
exist precisely so the secret need never touch the database, they take precedence over it, and when
one is present the UI refuses to write a secret to the DB at all. `docs/index.md` documents that
route, and certificate authentication — where nothing secret is stored by Matomo at all, only a path
— remains the strongest option.

---

## Not in scope, worth stating

* **The Exchange application access policy is what bounds the blast radius.** Every finding above is
  contained by it: even full compromise of the credential only permits sending as one shared mailbox.
  `docs/index.md` Part 5 treats it as a required step, with a verification command, for that reason.
* **`enable_plugin_upload`.** `docs/index.md` Part 6 now documents the UI upload route and asks the
  operator to switch the setting back off afterwards, because it is a standing remote-code-execution
  path for any superuser session.
* **Transport security to Microsoft.** All requests go through `Piwik\Http`, so Matomo's CA bundle,
  proxy configuration and TLS behaviour apply; `acceptInvalidSslCertificate` is passed as `false`,
  and after finding 1 the scheme can no longer be anything but `https`.

## Reporting a vulnerability

Email <security@missivus.com> with the details. Please do not open a public issue for a security
problem until it has been fixed.
