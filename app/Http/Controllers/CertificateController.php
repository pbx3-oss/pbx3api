<?php

namespace App\Http\Controllers;

use App\Models\Sysglobal;
use App\Models\Tenant;
use App\Services\Fleet\FleetPostureService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Certificates panel API: active source, Let's Encrypt status/renew, custom cert install/remove.
 * All privileged file access via syshelper. See pbx3/workingdocs/TLS_AND_CERTIFICATES.md and CERTIFICATES_PANEL_AND_API.md.
 */
class CertificateController extends Controller
{
    private const CUSTOM_FULLCHAIN = '/opt/pbx3/etc/ssl/custom/fullchain.pem';

    private const CUSTOM_PRIVKEY = '/opt/pbx3/etc/ssl/custom/privkey.pem';

    private const LE_DOMAIN_FILE = '/opt/pbx3/etc/identity/le-domain';

    /** Written by apply-active-cert.sh (readable by API/syshelper; avoids /etc/letsencrypt/live permissions). */
    private const TLS_ACTIVE_JSON = '/opt/pbx3/etc/identity/tls-active.json';

    private const LE_LIVE_BASE = '/etc/letsencrypt/live';

    private const APPLY_SCRIPT = '/opt/pbx3/scripts/apply-active-cert.sh';

    private const LE_REMOVE_SCRIPT = '/opt/pbx3/scripts/le-remove.sh';

    private const LE_FIRST_MULTI_SCRIPT = '/opt/pbx3/scripts/le-first-cert-multi.sh';

    private const LE_SYNC_SANS_SCRIPT = '/opt/pbx3/scripts/le-sync-cert-sans.sh';

    /** Long-running certbot via syshelper (Option A Step 2). */
    private const LE_SYSCMD_TIMEOUT = 120;

    /**
     * GET /certificates/active — which cert source is in use (custom | letsencrypt | snakeoil).
     */
    public function active()
    {
        $source = $this->determineActiveSource();

        return response()->json(['source' => $source], 200);
    }

    /**
     * GET /certificates/letsencrypt — status: configured, domain, expires_at, issuer, domains[] (tenant FQDNs).
     */
    public function letsencrypt()
    {
        $suggestedFqdn = $this->instanceFqdn();
        $published = $this->readTlsActiveJson();

        if ($published !== null && ($published['source'] ?? '') === 'letsencrypt') {
            return response()->json([
                'configured' => true,
                'domain' => $published['domain'] ?? null,
                'suggested_fqdn' => $suggestedFqdn,
                'expires_at' => $published['expires_at'] ?? null,
                'issuer' => $published['issuer'] ?? null,
                'domains' => $this->certificateFqdnList(),
                'cert_sans' => $published['cert_sans'] ?? [],
            ], 200);
        }

        $intendedDomains = $this->certificateFqdnList();
        $domain = $this->resolveLePrimaryDomain();

        if ($domain === null || ! $this->leFullchainExistsForLiveName($domain)) {
            return response()->json([
                'configured' => false,
                'domain' => $domain,
                'suggested_fqdn' => $suggestedFqdn,
                'expires_at' => null,
                'issuer' => null,
                'domains' => $intendedDomains,
                'cert_sans' => [],
            ], 200);
        }

        $fullchain = self::LE_LIVE_BASE.'/'.trim($domain).'/fullchain.pem';
        $certSans = $this->leSansFromFullchain($fullchain);

        [$enddateOut, $enddateErr] = pbx3_request_syscmd(
            'openssl x509 -enddate -noout -in '.escapeshellarg($fullchain).' 2>/dev/null'
        );
        $expiresAt = null;
        if ($enddateErr === null && preg_match('/notAfter=\s*(.+)/', $enddateOut ?? '', $m)) {
            $t = strtotime(trim($m[1]));
            if ($t !== false) {
                $expiresAt = date('Y-m-d', $t);
            }
        }

        [$issuerOut] = pbx3_request_syscmd(
            'openssl x509 -noout -issuer -in '.escapeshellarg($fullchain).' 2>/dev/null'
        );
        $issuer = null;
        if ($issuerOut !== null && preg_match('/issuer=(.+)/', $issuerOut, $m)) {
            $issuer = trim($m[1]);
        }

        return response()->json([
            'configured' => true,
            'domain' => trim($domain),
            'suggested_fqdn' => $suggestedFqdn,
            'expires_at' => $expiresAt,
            'issuer' => $issuer,
            'domains' => $intendedDomains,
            'cert_sans' => $certSans,
        ], 200);
    }

    /**
     * POST /certificates/letsencrypt/setup — first-time LE.
     * Fleet: instance FQDN only. Solo/direct: Option A (instance + tenant cluster.fqdn).
     * Body: { "email": "admin@example.com" }.
     * PBX3_SYSCMD_TIMEOUT or per-call 120s recommended for certbot.
     */
    public function setup(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'fqdn' => 'sometimes|string|max:253',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }
        $email = $request->input('email');

        $sans = $this->certificateFqdnList();
        if ($sans === []) {
            return response()->json([
                'message' => 'No instance or tenant FQDNs in database; cannot build certificate SAN list.',
            ], 422);
        }
        $primary = $sans[0];

        $existing = $this->resolveLePrimaryDomain();
        if ($existing !== null && $this->leFullchainExistsForLiveName($existing)) {
            return response()->json([
                'message' => 'Let\'s Encrypt is already configured. Use Renew or Sync to refresh the certificate.',
            ], 409);
        }

        $cmdParts = [self::LE_FIRST_MULTI_SCRIPT, escapeshellarg($primary), escapeshellarg($email)];
        foreach (array_slice($sans, 1) as $extra) {
            $cmdParts[] = escapeshellarg($extra);
        }
        $cmd = implode(' ', $cmdParts).' 2>&1';
        [$out, $err] = pbx3_request_syscmd($cmd, self::LE_SYSCMD_TIMEOUT);
        if ($err !== null) {
            return response()->json(['message' => 'Setup failed', 'detail' => $err], 502);
        }

        // syshelper does not return shell exit status; certbot can fail while still returning stdout.
        if (! $this->leFullchainExistsForLiveName(trim($primary))) {
            return response()->json([
                'message' => 'Let\'s Encrypt setup did not produce certificate files (HTTP-01 requires port 80 reachable from the internet for each name on the certificate).',
                'detail' => $this->leSyscmdDetailForClient($out),
            ], 502);
        }
        if ($this->certbotOutputLooksLikeFailure($out)) {
            return response()->json([
                'message' => 'Let\'s Encrypt setup reported a certbot error (certificate files may be stale — verify on disk).',
                'detail' => $this->leSyscmdDetailForClient($out),
            ], 502);
        }

        return response()->json([
            'message' => 'Let\'s Encrypt certificate obtained.',
            'output' => trim($out ?? ''),
            'domains' => $sans,
        ], 200);
    }

    /**
     * POST /certificates/letsencrypt/sync — manual re-issue with current tenant FQDN list (same cert name / le-domain).
     */
    public function sync(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }
        $email = $request->input('email');

        $domain = $this->resolveLePrimaryDomain();
        if ($domain === null || ! $this->leFullchainExistsForLiveName($domain)) {
            return response()->json([
                'message' => 'Let\'s Encrypt is not configured (no certificate on disk). Use Setup first.',
            ], 503);
        }

        $sans = $this->orderSansForLeSync($domain, $this->certificateFqdnList());
        if ($sans === []) {
            return response()->json([
                'message' => 'No instance or tenant FQDNs in database; cannot build certificate SAN list.',
            ], 422);
        }

        $cmdParts = [self::LE_SYNC_SANS_SCRIPT, escapeshellarg($email)];
        foreach ($sans as $fq) {
            $cmdParts[] = escapeshellarg($fq);
        }
        $cmd = implode(' ', $cmdParts).' 2>&1';
        [$out, $err] = pbx3_request_syscmd($cmd, self::LE_SYSCMD_TIMEOUT);
        if ($err !== null) {
            return response()->json(['message' => 'Sync failed', 'detail' => $err], 502);
        }

        if (! $this->leFullchainExistsForLiveName(trim($domain))) {
            return response()->json([
                'message' => 'Let\'s Encrypt sync did not leave certificate files in place.',
                'detail' => $this->leSyscmdDetailForClient($out),
            ], 502);
        }
        if ($this->certbotOutputLooksLikeFailure($out)) {
            return response()->json([
                'message' => 'Let\'s Encrypt sync appears to have failed (see certbot output).',
                'detail' => $this->leSyscmdDetailForClient($out),
            ], 502);
        }

        return response()->json([
            'message' => 'Certificate re-issued to match current instance and tenant FQDN list.',
            'output' => trim($out ?? ''),
            'domains' => $sans,
        ], 200);
    }

    /**
     * POST /certificates/letsencrypt/renew — trigger renewal then deploy hook (reload nginx + Asterisk).
     */
    public function renew()
    {
        $domain = $this->resolveLePrimaryDomain();
        if ($domain === null || ! $this->leFullchainExistsForLiveName($domain)) {
            return response()->json([
                'message' => 'Let\'s Encrypt is not configured (no certificate on disk).',
            ], 503);
        }

        // Open port 80, run certbot renew, close port 80 (PBX3_SYSCMD_TIMEOUT >= 90 recommended).
        [$out, $err] = pbx3_request_syscmd(
            '/opt/pbx3/scripts/le-renew-with-80.sh 2>&1',
            self::LE_SYSCMD_TIMEOUT
        );
        if ($err !== null) {
            return response()->json(['message' => 'Renewal failed', 'detail' => $err], 502);
        }
        if ($this->certbotOutputLooksLikeFailure($out)) {
            return response()->json([
                'message' => 'Renewal command reported a failure.',
                'detail' => $this->leSyscmdDetailForClient($out),
            ], 502);
        }
        if (stripos($out ?? '', 'No renewals were attempted') !== false ||
            stripos($out ?? '', 'not yet due for renewal') !== false) {
            return response()->json(['message' => 'No renewal needed.', 'output' => trim($out ?? '')], 200);
        }

        return response()->json(['message' => 'Renewal completed.', 'output' => trim($out ?? '')], 200);
    }

    /**
     * DELETE /certificates/letsencrypt — remove LE material; fallback to custom (if installed) or snakeoil.
     */
    public function letsencryptDestroy()
    {
        $domain = $this->resolveLePrimaryDomain();
        $configured = $domain !== null && $this->leFullchainExistsForLiveName($domain);
        [$leFile] = $this->readLeDomain();
        if (! $configured && trim((string) ($leFile ?? '')) === '') {
            return response()->json(['message' => 'Let\'s Encrypt is not configured.'], 404);
        }

        $cmd = self::LE_REMOVE_SCRIPT;
        if ($domain !== null && $domain !== '') {
            $cmd .= ' '.escapeshellarg($domain);
        }
        [$out, $err] = pbx3_request_syscmd($cmd.' 2>&1', self::LE_SYSCMD_TIMEOUT);
        if ($err !== null) {
            return response()->json(['message' => 'Failed to remove Let\'s Encrypt certificate', 'detail' => $err], 502);
        }

        return response()->json([
            'message' => 'Let\'s Encrypt certificate removed.',
            'output' => trim($out ?? ''),
        ], 200);
    }

    /**
     * GET /certificates/custom — is a purchased cert installed?
     */
    public function customIndex()
    {
        $installed = $this->customCertInstalled();

        return response()->json(['installed' => $installed], 200);
    }

    /**
     * POST /certificates/custom — install purchased cert (multipart: cert, key; or JSON: cert, key).
     */
    public function customStore(Request $request)
    {
        $certPem = null;
        $keyPem = null;

        if ($request->hasFile('cert') && $request->hasFile('key')) {
            $certPem = $request->file('cert')->get();
            $keyPem = $request->file('key')->get();
        } elseif ($request->input('cert') && $request->input('key')) {
            $certPem = $request->input('cert');
            $keyPem = $request->input('key');
        } else {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => ['cert' => ['Cert and key are required (files or JSON).'], 'key' => []],
            ], 422);
        }

        $certPem = is_string($certPem) ? $certPem : '';
        $keyPem = is_string($keyPem) ? $keyPem : '';

        if (! str_contains($certPem, '-----BEGIN') || ! str_contains($keyPem, '-----BEGIN')) {
            return response()->json([
                'message' => 'Invalid PEM format. Provide fullchain.pem (certificate + chain) and privkey.pem.',
            ], 422);
        }

        $cert = @openssl_x509_read($certPem);
        if ($cert === false) {
            return response()->json([
                'message' => 'Invalid certificate PEM format.',
            ], 422);
        }

        $key = @openssl_pkey_get_private($keyPem);
        if ($key === false) {
            return response()->json([
                'message' => 'Invalid private key PEM format.',
            ], 422);
        }

        if (! openssl_x509_check_private_key($cert, $key)) {
            return response()->json([
                'message' => 'Certificate and private key do not match.',
            ], 422);
        }

        $prefix = 'pbx3cert_'.Str::random(8);
        $tmpCert = '/tmp/'.$prefix.'_fullchain.pem';
        $tmpKey = '/tmp/'.$prefix.'_privkey.pem';
        file_put_contents($tmpCert, $certPem);
        file_put_contents($tmpKey, $keyPem);
        chmod($tmpCert, 0644);
        chmod($tmpKey, 0600);

        [$_, $mkdirErr] = pbx3_request_syscmd('mkdir -p /opt/pbx3/etc/ssl/custom');
        if ($mkdirErr !== null) {
            @unlink($tmpCert);
            @unlink($tmpKey);

            return response()->json(['message' => 'Failed to create custom cert directory', 'detail' => $mkdirErr], 502);
        }

        [$_, $mvErr] = pbx3_request_syscmd(
            '/bin/mv '.escapeshellarg($tmpCert).' '.escapeshellarg(self::CUSTOM_FULLCHAIN).' && '.
            '/bin/mv '.escapeshellarg($tmpKey).' '.escapeshellarg(self::CUSTOM_PRIVKEY)
        );
        if ($mvErr !== null) {
            @unlink($tmpCert);
            @unlink($tmpKey);

            return response()->json(['message' => 'Failed to install certificate', 'detail' => $mvErr], 502);
        }

        [$_, $chmodErr] = pbx3_request_syscmd(
            '/bin/chmod 644 '.escapeshellarg(self::CUSTOM_FULLCHAIN).' && '.
            '/bin/chmod 600 '.escapeshellarg(self::CUSTOM_PRIVKEY)
        );
        if ($chmodErr !== null) {
            // non-fatal; cert is in place
        }

        [$_, $applyErr] = pbx3_request_syscmd(self::APPLY_SCRIPT.' 2>&1');
        if ($applyErr !== null) {
            return response()->json([
                'message' => 'Certificate installed but reload failed. Cert is in place; fix config and reload manually.',
                'detail' => $applyErr,
            ], 500);
        }

        return response()->json(['message' => 'Purchased certificate installed.'], 200);
    }

    /**
     * DELETE /certificates/custom — remove purchased cert; fallback to LE or snakeoil.
     */
    public function customDestroy()
    {
        [$_, $err] = pbx3_request_syscmd(
            '/bin/rm -f '.escapeshellarg(self::CUSTOM_FULLCHAIN).' '.escapeshellarg(self::CUSTOM_PRIVKEY)
        );
        if ($err !== null) {
            return response()->json(['message' => 'Failed to remove certificate', 'detail' => $err], 502);
        }

        [$_, $applyErr] = pbx3_request_syscmd(self::APPLY_SCRIPT.' 2>&1');
        if ($applyErr !== null) {
            return response()->json([
                'message' => 'Certificate removed but reload failed. Fix config and reload nginx/Asterisk manually.',
                'detail' => $applyErr,
            ], 500);
        }

        return response()->json(['message' => 'Purchased certificate removed.'], 200);
    }

    /**
     * Intended LE SAN list for display / setup / sync.
     * Fleet nodes: instance FQDN only (TLS_AND_CERTIFICATES.md §0).
     * Solo/direct: Option A — instance + all tenant cluster.fqdn.
     *
     * @return list<string>
     */
    private function certificateFqdnList(): array
    {
        $primary = $this->leDomainFromFileOrNull() ?? $this->instanceFqdnFromGlobalsOnly();
        $tenants = [];
        $fleet = app(FleetPostureService::class)->isFleetNode();
        if (! $fleet) {
            $tenants = $this->tenantFqdnSortedList();
        }

        return $this->buildCertificateFqdnList($fleet, $primary, $tenants);
    }

    /**
     * Pure SAN list builder (testable). When $fleet is true, tenant FQDNs are ignored.
     *
     * @param  list<string>  $tenantFqdns
     * @return list<string>
     */
    protected function buildCertificateFqdnList(bool $fleet, ?string $primary, array $tenantFqdns): array
    {
        $out = [];
        $seen = [];
        if ($primary !== null && trim($primary) !== '') {
            $p = trim($primary);
            $out[] = $p;
            $seen[strtolower($p)] = true;
        }
        if ($fleet) {
            return $out;
        }
        foreach ($tenantFqdns as $f) {
            $f = trim((string) $f);
            if ($f === '') {
                continue;
            }
            $k = strtolower($f);
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $f;
        }

        return $out;
    }

    private function instanceFqdn(): ?string
    {
        return $this->instanceFqdnFromGlobalsOnly() ?? $this->leDomainFromFileOrNull();
    }

    private function instanceFqdnFromGlobalsOnly(): ?string
    {
        $g = Sysglobal::query()->where('pkey', 'global')->first(['fqdn']);
        if ($g === null) {
            return null;
        }
        $f = trim((string) ($g->fqdn ?? ''));

        return $f !== '' ? $f : null;
    }

    private function leDomainFromFileOrNull(): ?string
    {
        [$fromFile] = $this->readLeDomain();
        $f = trim((string) ($fromFile ?? ''));

        return $f !== '' ? $f : null;
    }

    /**
     * Primary LE live directory name: le-domain file, else cert on disk for globals.fqdn / nginx snippet.
     */
    private function resolveLePrimaryDomain(): ?string
    {
        [$fromFile] = $this->readLeDomain();
        if ($fromFile !== null && $fromFile !== '' && $this->leFullchainExistsForLiveName($fromFile)) {
            return trim($fromFile);
        }

        $node = $this->instanceFqdn();
        if ($node !== null && $this->leFullchainExistsForLiveName($node)) {
            $this->ensureLeDomainFile($node);

            return trim($node);
        }

        $fromNginx = $this->lePrimaryFromNginxSnippet();
        if ($fromNginx !== null && $this->leFullchainExistsForLiveName($fromNginx)) {
            $this->ensureLeDomainFile($fromNginx);

            return trim($fromNginx);
        }

        if ($fromFile !== null && $fromFile !== '') {
            return trim($fromFile);
        }

        return $node !== null ? trim($node) : null;
    }

    /**
     * le-sync-cert-sans.sh requires fqdn1 to match le-domain file exactly (certbot --cert-name).
     *
     * @param  list<string>  $sans
     * @return list<string>
     */
    private function orderSansForLeSync(?string $lePrimary, array $sans): array
    {
        [$fromFile] = $this->readLeDomain();
        $first = trim((string) ($fromFile ?? ''));
        if ($first === '') {
            $first = trim((string) ($lePrimary ?? ''));
        }
        if ($first === '') {
            return $sans;
        }

        $out = [$first];
        $seen = [strtolower($first) => true];
        foreach ($sans as $s) {
            $t = trim((string) $s);
            if ($t === '') {
                continue;
            }
            $k = strtolower($t);
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $t;
        }

        return $out;
    }

    private function ensureLeDomainFile(string $domain): void
    {
        $domain = trim($domain);
        if ($domain === '') {
            return;
        }
        [$existing] = $this->readLeDomain();
        if (trim($existing ?? '') === $domain) {
            return;
        }
        pbx3_request_syscmd('mkdir -p /opt/pbx3/etc/identity');
        pbx3_request_syscmd(
            'printf %s '.escapeshellarg($domain).' > '.escapeshellarg(self::LE_DOMAIN_FILE)
        );
    }

    private function lePrimaryFromNginxSnippet(): ?string
    {
        [$out] = pbx3_request_syscmd(
            'grep -E "^ssl_certificate[[:space:]]" '.escapeshellarg('/etc/nginx/snippets/pbx3-ssl-active.conf').
            ' 2>/dev/null | head -1'
        );
        if ($out !== null && preg_match('#/etc/letsencrypt/live/([^/]+)/fullchain\.pem#', $out, $m)) {
            return trim($m[1]);
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function leSansFromFullchain(string $fullchain): array
    {
        [$text] = pbx3_request_syscmd(
            'openssl x509 -noout -text -in '.escapeshellarg($fullchain).' 2>/dev/null'
        );
        if ($text === null || $text === '') {
            return [];
        }
        if (! preg_match('/X509v3 Subject Alternative Name:\s*\n\s*(.+)/s', $text, $m)) {
            return [];
        }
        $block = $m[1];
        $sans = [];
        if (preg_match_all('/DNS:([^,\s]+)/', $block, $dns)) {
            foreach ($dns[1] as $name) {
                $name = trim($name);
                if ($name !== '') {
                    $sans[] = $name;
                }
            }
        }

        return $sans;
    }

    /**
     * Distinct non-empty cluster.fqdn values, default tenant first (Option A 2.1).
     *
     * @return list<string>
     */
    private function tenantFqdnSortedList(): array
    {
        $rows = Tenant::query()
            ->whereNotNull('fqdn')
            ->where('fqdn', '!=', '')
            ->orderByRaw("CASE WHEN pkey = 'default' THEN 0 ELSE 1 END")
            ->orderBy('pkey')
            ->get(['fqdn', 'pkey']);

        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            $f = trim((string) $row->fqdn);
            if ($f === '') {
                continue;
            }
            $k = strtolower($f);
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $f;
        }

        return $out;
    }

    private function determineActiveSource(): string
    {
        $published = $this->readTlsActiveJson();
        if ($published !== null && in_array($published['source'] ?? '', ['custom', 'letsencrypt', 'snakeoil'], true)) {
            return $published['source'];
        }
        if ($this->customCertInstalled()) {
            return 'custom';
        }
        $domain = $this->resolveLePrimaryDomain();
        if ($domain !== null && $this->leFullchainExistsForLiveName($domain)) {
            return 'letsencrypt';
        }

        return 'snakeoil';
    }

    /**
     * @return array{source?: string, domain?: string|null, expires_at?: string|null, issuer?: string|null, cert_sans?: list<string>}|null
     */
    private function readTlsActiveJson(): ?array
    {
        [$out] = pbx3_request_syscmd('cat '.escapeshellarg(self::TLS_ACTIVE_JSON).' 2>/dev/null');
        if ($out === null || trim($out) === '') {
            return null;
        }
        $data = json_decode(trim($out), true);
        if (! is_array($data)) {
            return null;
        }
        if (isset($data['cert_sans']) && is_array($data['cert_sans'])) {
            $data['cert_sans'] = array_values(array_filter(array_map('strval', $data['cert_sans'])));
        }

        return $data;
    }

    private function customCertInstalled(): bool
    {
        [$out] = pbx3_request_syscmd(
            'test -f '.escapeshellarg(self::CUSTOM_FULLCHAIN).' && test -f '.escapeshellarg(self::CUSTOM_PRIVKEY).' && echo yes || echo no'
        );

        return trim($out ?? '') === 'yes';
    }

    private function leFullchainExistsForLiveName(string $liveName): bool
    {
        $liveName = trim($liveName);
        if ($liveName === '') {
            return false;
        }
        $fullchain = self::LE_LIVE_BASE.'/'.$liveName.'/fullchain.pem';
        $privkey = self::LE_LIVE_BASE.'/'.$liveName.'/privkey.pem';
        [$ok] = pbx3_request_syscmd(
            'test -f '.escapeshellarg($fullchain).' && test -f '.escapeshellarg($privkey).' && echo yes || echo no'
        );

        return trim($ok ?? '') === 'yes';
    }

    /**
     * syshelper does not return the shell exit code; use this on certbot combined stdout/stderr.
     */
    private function certbotOutputLooksLikeFailure(?string $out): bool
    {
        $o = $out ?? '';
        if ($o === '') {
            return false;
        }
        if (stripos($o, 'Some challenges have failed') !== false) {
            return true;
        }
        if (stripos($o, 'All authorizations were not finalized') !== false) {
            return true;
        }
        if (stripos($o, 'All renewals failed') !== false) {
            return true;
        }
        if (stripos($o, 'Exiting abnormally') !== false) {
            return true;
        }
        if (preg_match('/^\s*Certbot failed/m', $o)) {
            return true;
        }

        return false;
    }

    /**
     * LE helper scripts often run Shorewall open/close around certbot; combined stdout is huge.
     * Return a short client-safe excerpt (certbot / script lines only, capped length).
     */
    private function leSyscmdDetailForClient(?string $out): string
    {
        $raw = trim($out ?? '');
        if ($raw === '') {
            return '';
        }
        $lines = preg_split('/\R/u', $raw) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            if ($this->lineIsLeSyscmdFirewallNoise($line)) {
                continue;
            }
            $kept[] = $line;
        }
        $filtered = trim(implode("\n", $kept));
        if ($filtered === '') {
            $filtered = $raw;
        }
        $max = 3500;
        if (strlen($filtered) > $max) {
            return '…'.substr($filtered, -$max);
        }

        return $filtered;
    }

    private function lineIsLeSyscmdFirewallNoise(string $line): bool
    {
        if (trim($line) === '') {
            return true;
        }
        if (stripos($line, 'shorewall') !== false) {
            return true;
        }
        if (preg_match('/iptables-restore|ip6tables-restore/', $line) === 1) {
            return true;
        }

        return false;
    }

    /** @return array{0: string|null, 1: string|null} [domain content, error] */
    private function readLeDomain(): array
    {
        [$out, $err] = pbx3_request_syscmd('cat '.escapeshellarg(self::LE_DOMAIN_FILE).' 2>/dev/null');
        if ($err !== null || $out === null) {
            return [null, $err];
        }

        return [trim($out), null];
    }
}
