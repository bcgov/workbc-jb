# WorkBC tester IP portal

Self-serve page for testers whose home IP address has changed. The dev sites
(`dev.workbc.ca`, `dev-api-jobboard.workbc.ca`, …) sit behind the CloudFront web ACL
`WebACL-CF`, which blocks everything except the addresses in the WAF IP sets `tester_ipv4`
and `tester_ipv6`. This portal lets a tester add their own address:

1. Open the portal link and sign in with IDIR (Keycloak, same flow as the Job Board admin).
2. The page shows the public address the request arrived from. Nothing is typed in.
3. Press **Add my IP address**. IPv4 goes into `tester_ipv4` as a `/32`, IPv6 into
   `tester_ipv6` as its `/64` network. WAF takes a minute or two to apply the change.

Plain PHP 8.3 on Apache, no database, no server-side session (cookies are encrypted with
`APP_SECRET`), so it can run as any number of replicas.

## What it does and does not do

- The address comes only from a value the browser cannot forge (`CloudFront-Viewer-Address`);
  there is no field to post an address into. Private and reserved addresses are refused.
- It only ever **adds**. The IP set has no notion of who owns an entry, so a tester's old
  address stays until someone removes it in the WAF console. Every addition is written to the
  pod log as a `tester_ip_register` JSON line (IDIR username, address, set, result); that log is
  the only record of who added what.
- Entries already in the set (including ones added by hand) are left untouched. Concurrent
  additions are retried on the WAF lock token, so nobody's entry is lost.
- By default any IDIR account may use it. Set `ALLOWED_USERS` to restrict it to named usernames.

## IPv4 and IPv6

A browser reaches the portal over one address family, so one visit reveals one address, while
the dev sites may be reached over either. To pick up the other one, the page can call the same
portal on a single-family host name (`/probe`), which returns that address in a token sealed for
the signed-in user; the button then adds both.

- `IPV4_PROBE_URL`: a host that only resolves to IPv4. With CloudFront that is a second
  distribution with **IPv6 disabled** pointing at the same origin (a CNAME to a normal
  distribution always answers on both families).
- `IPV6_PROBE_URL`: a host that only resolves to IPv6. CloudFront cannot be made IPv6-only, so
  this needs a DNS provider that can publish an AAAA-only alias record. Optional: a dual-stack
  browser normally connects to the main host over IPv6 already, so main host + IPv4 probe covers
  nearly everyone.

With neither set, the portal adds just the address the visit came from.

## Running locally

```sh
cd src/tester-portal
composer install            # add --ignore-platform-req=ext-simplexml if your PHP lacks it
php tests/run_tests.php     # no AWS or Keycloak needed

APP_ENV=Development PUBLIC_URL=http://localhost:8082 APP_SECRET="$(openssl rand -base64 48)" \
DEV_MODE_BYPASS_ENABLED=true DEV_CLIENT_IP=203.0.113.9 WAF_DRY_RUN=true \
php -S 127.0.0.1:8082 -t public public/index.php
```

`WAF_DRY_RUN=true` logs instead of calling AWS. Without it (and with `WAF_IPV4_SET_ID` /
`WAF_IPV6_SET_ID` set) the usual `AWS_*` credentials are used against the real sets.
All settings are described in `.env.example`.

## Deploying (dev)

The cluster side is `yaml/tester-portal.yaml`. These pieces live outside the repo and must
exist first:

1. **ECR repository** `jb-tester-portal` in the tools account, same permissions as `jb-admin`.
   CI pushes to it; the push step is `continue-on-error` until the repository exists.
2. **IAM role** for the pod, attached with an EKS Pod Identity association
   (cluster `workbc-cluster2`, namespace `app`, service account `tester-portal-sa`), trust
   principal `pods.eks.amazonaws.com` with `sts:AssumeRole` + `sts:TagSession`, and only:

   ```json
   {
     "Version": "2012-10-17",
     "Statement": [{
       "Effect": "Allow",
       "Action": ["wafv2:GetIPSet", "wafv2:UpdateIPSet"],
       "Resource": [
         "arn:aws:wafv2:us-east-1:396067939651:global/ipset/tester_ipv4/298d14e2-2654-4b7f-b060-bad554d1387f",
         "arn:aws:wafv2:us-east-1:396067939651:global/ipset/tester_ipv6/e3cc9aaa-8cdf-46d8-95fd-2f8a55b3295a"
       ]
     }]
   }
   ```
3. **Keycloak client** in the `standard` realm (Common Hosted SSO request, IDIR only,
   confidential, PKCE) with redirect URI `https://dev-tester-jobboard.workbc.ca/signin-oidc`
   and post-logout URI `https://dev-tester-jobboard.workbc.ca/signed-out`. Put the client id in
   the ConfigMap and the secret in `tester-portal-secret`.
4. **Load balancer**: a target group (instance targets, HTTP, node port 30088, health check
   `/health`) and a host rule on the dev ALB, the same way `jb-adm-target-group` is set up. Its
   ARN goes into the `TargetGroupBinding`.
5. **CloudFront distribution** for `dev-tester-jobboard.workbc.ca` (the `*.workbc.ca`
   certificate already covers it), origin = the new ALB host name, with:
   - **not `WebACL-CF`**. That ACL only admits addresses already in the tester sets, so the
     people who need the portal could not open it. Use no ACL, or one that only geo-restricts.
   - an origin request policy that forwards the **`CloudFront-Viewer-Address`** header, all
     cookies and all query strings; cache policy `CachingDisabled`;
   - origin custom header **`X-Origin-Verify: <ORIGIN_VERIFY_SECRET>`**. The ALB can be reached
     without CloudFront, and there the address header could be forged; with the secret set the
     portal answers 403 to anything that did not come through this distribution.
6. **DNS**: `dev-tester-jobboard.workbc.ca` CNAME to the distribution.
7. Optional IPv4 probe host: a second distribution, IPv6 disabled, same origin and settings,
   alias e.g. `dev-tester-jobboard-v4.workbc.ca`; set `IPV4_PROBE_URL` to it.

Then create the secret and apply the manifest (commands are at the top of the YAML file).
After that, every merge to `ams` rolls the new image out with the rest of the dev deployment.

Check after deploying: open the portal from an address that is not yet in the set, press the
button, and confirm with

```sh
aws wafv2 get-ip-set --scope CLOUDFRONT --region us-east-1 --name tester_ipv4 \
  --id 298d14e2-2654-4b7f-b060-bad554d1387f --query 'IPSet.Addresses'
kubectl logs deploy/jb-tester-portal -n app | grep tester_ip_register
```
