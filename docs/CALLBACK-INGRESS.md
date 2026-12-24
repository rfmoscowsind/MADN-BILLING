# Sandbox callback ingress

The approved public URL is `https://madnnet.my.id/payment/tripay/callback`.
The application handler remains `POST /payment/tripay/callback`.
An exact location at the existing reverse proxy maps the public path to this
handler. No application route aliases or broad `/api` proxy are required.

Use `infra/nginx/tripay-callback.conf.template` in this domain's server block.
Substitute the private staging address, certificate name and public certificate
trust file through the controlled deployment procedure. Upstream TLS verification
must remain enabled. The trust file contains certificates only, never private keys.
Other domain locations, DNS, certificates and applications stay under their
existing configuration. Do not install this location in a global NPM include.

The route accepts POST only and bounds bodies to 16 KiB. Signature/event headers
and the raw body pass unchanged. Cookies and Authorization headers are unnecessary
for this webhook and are not forwarded. Upstream retries are disabled; the ledger
still independently enforces idempotency when the provider delivers duplicates.
Application rate limiting remains 120 requests per minute on the callback handler.

## Activation and verification

1. Identify the domain's actual upstream and payment store. A development source
   with no pending payments does not prove that a different domain upstream has
   none. Record the current routing and relevant read-only results privately.
2. Back up the existing proxy host configuration and its persisted configuration
   record. Rehearse a rollback without overwriting unrelated proxy hosts.
3. Deploy and health-check the qualified staging candidate. Preserve its app key,
   private management access and database TLS configuration.
4. Render the exact location, validate it with the installed nginx version, and
   persist it in the approved proxy host configuration. Reload only after the full
   nginx configuration test succeeds; restore the prior configuration on failure.
5. Verify method and body-size handling, TLS verification, and routing to this
   exact handler. Confirm that the new application's dashboard and other API paths
   are not reachable through this location. Do not use real customer references.
6. Supply rotated sandbox credentials using the server-side secret mechanism and
   configure merchant `T31532`, the approved callback URL, allowed VA channels,
   and the explicit organization. Keep provider access disabled until complete.
7. Run the authorized sandbox lifecycle with valid signatures, canonical detail
   lookup, repeated callbacks, expiry/failure, reconciliation and reversal review.
   No real funds are part of this acceptance run.

A route that reaches a disabled gateway and returns `503` proves ingress only.
It does not prove provider authentication, a successful sandbox transaction,
ledger reconciliation, or refund support. Keep these statuses separate in the
release evidence.

The implementation uses nginx's documented
[upstream certificate verification](https://nginx.org/en/docs/http/ngx_http_proxy_module.html#proxy_ssl_verify)
and a per-host advanced configuration supported by the
[Nginx Proxy Manager template](https://github.com/NginxProxyManager/nginx-proxy-manager/blob/develop/backend/templates/proxy_host.conf).
