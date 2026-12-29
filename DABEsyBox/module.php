<?php

declare(strict_types=1);

class DABEsyBox extends IPSModule
{
    // Login (Keycloak SSO) und Daten-API der H2D-App
    private const SSO_BASE      = 'https://dabsso.dabpumps.com';
    private const SSO_PATH      = '/auth/realms/dwt-group/protocol/openid-connect';
    private const API_BASE      = 'https://api.eu.dabcs.it';
    private const CLIENT_ID     = 'h2d-mobile';
    private const REDIRECT_URI  = 'dabiopapp://Welcome';
    private const APP_AUTH      = 'vwLbTh3HKJdjHRHzdEHen43PyffAc9gK'; // fixe App-Kennung, kein Benutzergeheimnis
    private const USER_AGENT    = 'DabIopApp/1.8.6';

    // Wartezeit nach abgelehntem Login, damit DAB das Konto nicht sperrt
    private const LOGIN_DELAY_MIN = 600;
    private const LOGIN_DELAY_INC = 300;
    private const LOGIN_DELAY_MAX = 1800;

    private const ONLINE_TIMEOUT = 300; // Sekunden ohne Update bis "offline"

    // Grund des letzten Fehlschlags (nur innerhalb eines Aufrufs): Statuscode + Text
    private $failCode = 0;
    private $failText = '';

    public function Create()
    {
        parent::Create();

        // Zugangsdaten
        $this->RegisterPropertyString('Username', '');
        $this->RegisterPropertyString('Password', '');

        // Auswahl Installation / Gerät (leer = erstes verfügbares)
        $this->RegisterPropertyString('InstallationID', '');
        $this->RegisterPropertyString('Serial', '');

        // Abrufintervall
        $this->RegisterPropertyInteger('UpdateInterval', 60);

        // Erweiterte Werte mit anlegen
        $this->RegisterPropertyBoolean('CreateAdvanced', false);

        // Token-Cache (Attribute überleben Neustart)
        $this->RegisterAttributeString('AccessToken', '');
        $this->RegisterAttributeInteger('TokenExpiry', 0);
        $this->RegisterAttributeString('RefreshToken', '');
        $this->RegisterAttributeInteger('LoginRetryAt', 0);
        $this->RegisterAttributeInteger('LoginRetryCount', 0);
        $this->RegisterAttributeString('DeviceID', '');
        $this->RegisterAttributeString('CachedInstallation', '');
        $this->RegisterAttributeInteger('LastSuccess', 0);

        // Variablenprofile
        $this->RegisterProfiles();

        // Timer für den zyklischen Abruf
        $this->RegisterTimer('Update', 0, 'DABEsy_Update($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        // Zugangsdaten könnten geändert sein: Sitzung und Wartezeit verwerfen
        $this->ClearSession();
        $this->WriteAttributeInteger('LoginRetryAt', 0);
        $this->WriteAttributeInteger('LoginRetryCount', 0);
        $this->WriteAttributeString('CachedInstallation', '');

        $username = $this->ReadPropertyString('Username');
        $password = $this->ReadPropertyString('Password');

        if ($username === '' || $password === '') {
            $this->SetStatus(104); // inaktiv: Konfiguration unvollständig
            $this->SetTimerInterval('Update', 0);
            return;
        }

        $this->SetStatus(102); // aktiv

        $interval = $this->ReadPropertyInteger('UpdateInterval');
        $this->SetTimerInterval('Update', $interval > 0 ? $interval * 1000 : 0);
    }

    /**
     * Zyklischer Datenabruf (vom Timer oder manuell aufgerufen)
     */
    public function Update()
    {
        $token = $this->GetToken();
        $dum = $token === false ? false : $this->FindDevice($token);
        if ($dum === false) {
            $this->HandleFailure();
            return;
        }

        $this->SetStatus(102);
        $this->WriteAttributeInteger('LastSuccess', time());
        $this->ProcessStatus($dum);
    }

    /**
     * Konfigurations-Button: Verbindung testen
     */
    public function TestConnection()
    {
        $token = $this->GetToken(true);
        if ($token === false) {
            echo $this->Translate($this->failText);
            return;
        }

        $list = $this->GetInstallations($token);
        if ($list === false) {
            echo $this->Translate($this->failText);
            return;
        }
        if (count($list) === 0) {
            echo $this->Translate('Login successful, but no installations found.');
            return;
        }

        $msg = $this->Translate('Login successful!') . "\n\n";
        $msg .= $this->Translate('Found installations:') . "\n";
        foreach ($list as $inst) {
            $iid  = $inst['installation_id'] ?? '?';
            $name = ($inst['name'] ?? '') ?: (($inst['description'] ?? '') ?: $this->Translate('Unnamed'));
            $msg .= "  • {$name} ({$iid})\n";
            $devices = $this->ApiRequest('GET', '/mobile/v1/installations/' . rawurlencode($iid) . '/dums', $token);
            foreach (($devices['dums'] ?? []) as $dev) {
                $dn = $dev['name'] ?? $dev['ProductName'] ?? 'Device';
                $sn = $dev['serial'] ?? '?';
                $msg .= "      → {$dn} (SN: {$sn})\n";
            }
        }
        echo $msg;
    }

    /**
     * Konfigurations-Button: Listet alle Parameter auf, die der aktuelle
     * Account schreiben darf (inkl. Typ, Einheit, Wertebereich).
     */
    public function ListWritableParams()
    {
        $token = $this->GetToken();
        if ($token === false) {
            echo $this->Translate($this->failText);
            return;
        }

        $dum = $this->FindDevice($token, true);
        if ($dum === false) {
            echo $this->Translate('Could not load device configuration.');
            return;
        }

        $params = $dum['_params'];
        if (count($params) === 0) {
            echo $this->Translate('No parameters found in configuration.');
            return;
        }

        // Nach Rolle filtern: schreibbar, wenn "change" eine Customer-Rolle enthält
        $customerRoles = ['CUSTOMER', 'CUSTOMER-PRO', 'CUSTOMER_PRO', 'CUSTOMER_FREE'];
        $writable = [];
        foreach ($params as $p) {
            $change = $p['change'] ?? [];
            if (!is_array($change)) {
                $change = [];
            }
            $canWrite = count(array_intersect($change, $customerRoles)) > 0;
            if ($canWrite) {
                $writable[] = $p;
            }
        }

        if (count($writable) === 0) {
            echo $this->Translate('No writable parameters available for this account (you may need an installer account).');
            return;
        }

        $msg = $this->Translate('Writable parameters for this account:') . "\n\n";
        foreach ($writable as $p) {
            $key  = $p['name'] ?? '?';
            $type = $p['type'] ?? '?';
            $unit = $p['unit'] ?? '';
            $line = "• {$key}  [{$type}]";

            if ($type === 'measure') {
                $min = $p['min'] ?? $p['warn_low'] ?? '?';
                $max = $p['max'] ?? $p['warn_hi'] ?? '?';
                $w   = $p['weight'] ?? 1;
                $line .= "  Bereich {$min}–{$max} {$unit}  (weight {$w})";
            } elseif ($type === 'enum') {
                $vals = [];
                foreach (($p['values'] ?? []) as $v) {
                    if (is_array($v) && count($v) >= 2) {
                        $vals[] = "{$v[0]}={$v[1]}";
                    }
                }
                $line .= '  Werte: ' . implode(', ', $vals);
            }
            $msg .= $line . "\n";
        }
        $msg .= "\n" . $this->Translate('Use DABEsy_SetParameter(InstanceID, "Key", value) to write.');
        echo $msg;
    }

    /**
     * Schreibt einen Parameter auf die Pumpe.
     * $value ist der reale Wert (z.B. 3.5 für 3,5 bar) - die Codierung
     * (Skalierung, Enum-Auflösung) passiert anhand der Geräte-Metadaten.
     */
    public function SetParameter(string $Key, $Value): bool
    {
        $token = $this->GetToken();
        if ($token === false) {
            $this->SendDebug('SetParameter', 'Login fehlgeschlagen', 0);
            return false;
        }

        $dum = $this->FindDevice($token, true);
        if ($dum === false) {
            $this->SendDebug('SetParameter', $this->failText, 0);
            return false;
        }
        // Ohne Metadaten ist die Skalierung unbekannt - dann lieber nichts schreiben
        if (count($dum['_params']) === 0) {
            $this->SendDebug('SetParameter', 'Keine Geräte-Metadaten, Schreiben abgebrochen', 0);
            return false;
        }

        // Wert anhand der Metadaten codieren
        $code = $this->EncodeValue($dum['_params'], $Key, $Value);

        $path = '/mobile/v1/dums/' . rawurlencode($dum['serial']) . '/setparam?skipLogging=false';
        $response = $this->ApiRequest('POST', $path, $token, ['key' => $Key, 'value' => $code]);
        if ($response === false) {
            $this->SendDebug('SetParameter', "Schreiben von {$Key} (code {$code}) fehlgeschlagen", 0);
            return false;
        }
        $this->SendDebug('SetParameter', "{$Key} (code {$code}) gesetzt", 0);

        // Neuen Wert sofort anzeigen; die Cloud liefert ihn erst verzögert zurück.
        // Der nächste zyklische Abruf bestätigt oder korrigiert ihn.
        $def = $this->GetVariableMap()[$Key] ?? null;
        if ($def !== null) {
            $this->SetValueSafe($Key, $this->ConvertValue($code, $def[1], $def[3]));
        }
        return true;
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'Update') {
            $this->Update();
            return;
        }

        // Aktions-Variablen: Ident entspricht dem API-Key
        if (in_array($Ident, $this->GetActionKeys(), true)) {
            $ok = $this->SetParameter($Ident, $Value);
            if (!$ok) {
                $this->SendDebug('RequestAction', "Schreiben von {$Ident} fehlgeschlagen", 0);
            }
            // Bei Erfolg hat SetParameter die Variable bereits aktualisiert.
            // Bei Misserfolg bleibt der alte Wert stehen.
            return;
        }

        throw new Exception('Invalid Ident');
    }

    /**
     * Keys, die als bedienbare Standardaktion freigeschaltet werden.
     * Ob der Account sie tatsächlich schreiben darf, zeigt
     * "Schreibbare Parameter auflisten".
     */
    private function GetActionKeys(): array
    {
        return [
            'SP_SetpointPressureBar',   // Soll-Druck (Slider 1–5,5 bar)
            'SleepModeEnable',          // Sleep Mode an/aus (Schalter)
            'AY_AntiCycling',           // Anti-Cycling (Aus/Ein/Smart)
            'EK_LowPressEnable',        // Niederdruckschutz (Aus/Automatik/Manuell)
            'PowerShowerCommand',       // Power Shower (Aus/Start/Stopp)
        ];
    }

    // ========================================================
    // TOKEN-VERWALTUNG (mit Caching)
    // ========================================================

    private function GetToken(bool $forceNew = false)
    {
        // Timer, Visualisierung und Skripte können gleichzeitig kommen
        $lock = 'DABEsy_Login_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 60000)) {
            return $this->Fail(204, 'DAB login service not reachable');
        }
        try {
            return $this->GetTokenLocked($forceNew);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function GetTokenLocked(bool $forceNew)
    {
        if (!$forceNew) {
            $cached = $this->ReadAttributeString('AccessToken');
            if ($cached !== '' && $this->ReadAttributeInteger('TokenExpiry') > time() + 30) {
                return $cached;
            }

            // Abgelaufen: mit Refresh-Token erneuern, ohne Passwort-Login
            $refresh = $this->ReadAttributeString('RefreshToken');
            if ($refresh !== '') {
                $rsp = $this->SsoRequest('POST', self::SSO_BASE . self::SSO_PATH . '/token', [
                    'grant_type'    => 'refresh_token',
                    'refresh_token' => $refresh,
                    'client_id'     => self::CLIENT_ID,
                ]);
                if ($rsp['code'] === 200) {
                    $token = $this->StoreTokens($rsp['body']);
                    if ($token !== false) {
                        return $token;
                    }
                } elseif ($rsp['code'] !== 400 && $rsp['code'] !== 401) {
                    // Netz-/Serverproblem: Refresh-Token behalten, später erneut
                    return $this->Fail(204, 'DAB login service not reachable');
                }
                $this->ClearSession();
            }

            $wait = $this->ReadAttributeInteger('LoginRetryAt') - time();
            if ($wait > 0) {
                $this->SendDebug('Login', "Nächster Versuch in {$wait} s", 0);
                return $this->Fail(0, 'Login paused after failed attempt');
            }
        }

        return $this->Login();
    }

    /**
     * Anmeldung wie die H2D-App: OpenID Connect mit PKCE über das DAB-SSO.
     */
    private function Login()
    {
        $username = $this->ReadPropertyString('Username');
        $password = $this->ReadPropertyString('Password');
        if ($username === '' || $password === '') {
            return $this->Fail(104, 'Inactive - please enter email and password');
        }

        $state     = $this->Base64UrlEncode(random_bytes(16));
        $verifier  = $this->Base64UrlEncode(random_bytes(64));
        $challenge = $this->Base64UrlEncode(hash('sha256', $verifier, true));

        // Schritt 1: Login-Seite holen (Cookies bleiben im curl-Handle)
        $ch = curl_init();
        $page = $this->SsoRequest('GET', self::SSO_BASE . self::SSO_PATH . '/auth?' . http_build_query([
            'client_id'             => self::CLIENT_ID,
            'response_type'         => 'code',
            'state'                 => $state,
            'scope'                 => 'openid profile email phone',
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
            'redirect_uri'          => self::REDIRECT_URI,
        ]), null, $ch);
        if ($page['code'] !== 200) {
            return $this->Fail(204, 'DAB login service not reachable');
        }

        // Das Passwort geht ausschließlich an den DAB-SSO-Server
        $action = $this->ParseLoginAction($page['body']);
        if (strpos($action, self::SSO_BASE . '/') !== 0) {
            return $this->Fail(204, 'DAB login page has changed - module update required');
        }

        // Schritt 2: Zugangsdaten senden. Wartezeit vorab setzen, Erfolg löscht sie.
        $count = $this->ReadAttributeInteger('LoginRetryCount');
        $delay = min(self::LOGIN_DELAY_MIN + $count * self::LOGIN_DELAY_INC, self::LOGIN_DELAY_MAX);
        $this->WriteAttributeInteger('LoginRetryAt', time() + $delay);
        $this->WriteAttributeInteger('LoginRetryCount', $count + 1);

        $auth = $this->SsoRequest('POST', $action, ['username' => $username, 'password' => $password], $ch);
        if (strpos($auth['location'], self::REDIRECT_URI) !== 0) {
            $pageId = preg_match('/"pageId"\s*:\s*"([^"]+)"/', $auth['body'], $m) ? $m[1] : '';
            $this->SendDebug('Login', "Abgelehnt: HTTP {$auth['code']}, Seite '{$pageId}'", 0);
            if ($pageId === 'login.ftl') {
                return $this->Fail(201, 'Login failed. Please check username and password.');
            }
            if ($auth['code'] === 0 || $auth['code'] >= 500) {
                return $this->Fail(204, 'DAB login service not reachable');
            }
            return $this->Fail(204, 'DAB requires an action - please log in once in the H2D app');
        }

        parse_str((string) parse_url($auth['location'], PHP_URL_QUERY), $query);
        if (($query['code'] ?? '') === '' || !hash_equals($state, (string) ($query['state'] ?? ''))) {
            return $this->Fail(204, 'DAB login page has changed - module update required');
        }

        // Schritt 3: Code gegen Tokens tauschen
        $rsp = $this->SsoRequest('POST', self::SSO_BASE . self::SSO_PATH . '/token', [
            'grant_type'    => 'authorization_code',
            'code'          => $query['code'],
            'code_verifier' => $verifier,
            'client_id'     => self::CLIENT_ID,
            'redirect_uri'  => self::REDIRECT_URI,
        ], $ch);
        $token = $rsp['code'] === 200 ? $this->StoreTokens($rsp['body']) : false;
        if ($token === false) {
            return $this->Fail(204, 'DAB login service not reachable');
        }

        $this->WriteAttributeInteger('LoginRetryAt', 0);
        $this->WriteAttributeInteger('LoginRetryCount', 0);
        return $token;
    }

    /**
     * Liest die Ziel-URL des Login-Formulars. Seit Nov. 2026 steht sie im
     * JavaScript-Objekt kcContext, davor im <form action="...">.
     */
    private function ParseLoginAction(string $html): string
    {
        if (!preg_match('/"loginAction"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $html, $m)
            && !preg_match('/<form[^>]*\saction\s?=\s?"(.*?)"/s', $html, $m)) {
            return '';
        }
        return html_entity_decode(str_replace('\\/', '/', $m[1]), ENT_QUOTES);
    }

    private function StoreTokens(string $json)
    {
        $data  = json_decode($json, true);
        $token = $data['access_token'] ?? '';
        if (!is_string($token) || $token === '') {
            return false;
        }

        $expiresIn = intval($data['expires_in'] ?? 0);
        $expiry = $expiresIn > 0 ? time() + $expiresIn : ($this->ParseJwtExpiry($token) ?: time() + 300);
        $this->WriteAttributeString('AccessToken', $token);
        $this->WriteAttributeInteger('TokenExpiry', $expiry);
        $this->WriteAttributeString('RefreshToken', (string) ($data['refresh_token'] ?? ''));
        return $token;
    }

    private function ClearSession()
    {
        $this->WriteAttributeString('AccessToken', '');
        $this->WriteAttributeInteger('TokenExpiry', 0);
        $this->WriteAttributeString('RefreshToken', '');
    }

    // ========================================================
    // FEHLERBEHANDLUNG
    // ========================================================

    private function Fail(int $code, string $text): bool
    {
        $this->failCode = $code;
        $this->failText = $text;
        $this->SendDebug('Fehler', $text, 0);
        return false;
    }

    private function HandleFailure()
    {
        // Code 0 = Login pausiert: bisherigen Fehlerstatus stehen lassen
        if ($this->failCode !== 0 && $this->GetStatus() !== $this->failCode) {
            $this->SetStatus($this->failCode);
            $this->LogMessage($this->Translate($this->failText), KL_WARNING);
        }

        // Ohne frische Daten darf "Online" nicht auf An stehen bleiben
        if (time() - $this->ReadAttributeInteger('LastSuccess') > self::ONLINE_TIMEOUT) {
            $this->SetValueSafe('Online', false);
        }
    }

    private function Base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function ParseJwtExpiry(string $jwt): int
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return 0;
        }
        $payload = json_decode($this->Base64UrlDecode($parts[1]), true);
        return intval($payload['exp'] ?? 0);
    }

    private function Base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/')) ?: '';
    }

    // ========================================================
    // GERÄTE-AUFLÖSUNG
    // ========================================================

    /**
     * Liste der Installationen oder false bei API-Fehler.
     */
    private function GetInstallations(string $token)
    {
        $data = $this->ApiRequest('GET', '/mobile/v1/installations', $token);
        if ($data === false) {
            return false;
        }
        return $data['installations'] ?? $data['values'] ?? $data['rows'] ?? [];
    }

    /**
     * Sucht das konfigurierte (sonst das erste) Gerät. Der Datensatz enthält
     * bereits den Status; mit $withConfig zusätzlich '_params' (Metadaten).
     */
    private function FindDevice(string $token, bool $withConfig = false)
    {
        $serial = $this->ReadPropertyString('Serial');
        $fixed  = $this->ReadPropertyString('InstallationID');
        $cached = $this->ReadAttributeString('CachedInstallation');

        if ($fixed !== '') {
            $ids = [$fixed];
        } elseif ($cached !== '') {
            $ids = [$cached];
        } else {
            $list = $this->GetInstallations($token);
            if ($list === false) {
                return false;
            }
            $ids = array_filter(array_column($list, 'installation_id'));
        }

        foreach ($ids as $id) {
            $path = '/mobile/v1/installations/' . rawurlencode($id) . '/dums' . ($withConfig ? '?include_configuration=true' : '');
            $data = $this->ApiRequest('GET', $path, $token);
            if ($data === false) {
                $this->WriteAttributeString('CachedInstallation', '');
                return false;
            }
            foreach (($data['dums'] ?? []) as $dum) {
                if (($dum['serial'] ?? '') === '' || ($serial !== '' && $dum['serial'] !== $serial)) {
                    continue;
                }
                if ($withConfig) {
                    $cfg = $data['configurations'][$dum['configuration_id'] ?? ''] ?? [];
                    $dum['_params'] = $cfg['metadata']['params'] ?? $cfg['params'] ?? [];
                }
                $this->WriteAttributeString('CachedInstallation', $id);
                return $dum;
            }
        }

        $this->WriteAttributeString('CachedInstallation', '');
        return $this->Fail(202, 'No device found in account');
    }

    /**
     * Codiert einen realen Wert in den von der API erwarteten Code,
     * basierend auf Typ und weight aus den Metadaten.
     */
    private function EncodeValue(array $params, string $key, $value): string
    {
        foreach ($params as $p) {
            if (($p['name'] ?? '') !== $key) {
                continue;
            }
            $type = $p['type'] ?? '';
            if ($type === 'measure') {
                $weight = $p['weight'] ?? 1;
                if ($weight && $weight != 1 && $weight != 0) {
                    return (string) intval(round($value / $weight));
                }
                return (string) intval($value);
            }
            if ($type === 'enum') {
                // Boolean (z.B. von einem ~Switch) auf 1/0 abbilden
                if (is_bool($value)) {
                    return $value ? '1' : '0';
                }
                $valueStr = (string) $value;
                foreach (($p['values'] ?? []) as $v) {
                    if (!is_array($v) || count($v) < 2) {
                        continue;
                    }
                    // Direkter Code-Treffer (Wert ist bereits der Code, z.B. "1")
                    if ((string) $v[0] === $valueStr) {
                        return (string) $v[0];
                    }
                    // Label-Treffer (Wert ist der Klartext, z.B. "Enable")
                    if ((string) $v[1] === $valueStr) {
                        return (string) $v[0];
                    }
                }
            }
            break;
        }
        // Fallback: Wert unverändert
        return (string) $value;
    }

    // ========================================================
    // STATUS-VERARBEITUNG
    // ========================================================

    private function ProcessStatus(array $status)
    {
        // Zeitstempel kommt als ISO-Text oder als Unix-Zeit in Millisekunden
        $ts = $status['statusts'] ?? '';
        if (is_int($ts) || is_float($ts)) {
            $ts = gmdate('Y-m-d\TH:i:s\Z', intval($ts / 1000));
        }

        // Online-Angabe der Cloud, sonst anhand des Zeitstempels
        if (is_bool($status['online'] ?? null)) {
            $online = $status['online'];
        } else {
            $online = $ts !== '' && (time() - strtotime($ts)) < self::ONLINE_TIMEOUT;
        }
        $this->MaintainVariable('Online', $this->Translate('Online'), VARIABLETYPE_BOOLEAN, '~Switch', 1, true);
        $this->SetValueSafe('Online', $online);

        $this->MaintainVariable('LastUpdate', $this->Translate('Last Update'), VARIABLETYPE_STRING, '', 2, true);
        $this->SetValueSafe('LastUpdate', $ts);

        // Statuswerte parsen
        $values = $status['status'] ?? '{}';
        if (is_string($values)) {
            $values = json_decode($values, true);
        }
        if (!is_array($values)) {
            return;
        }

        $advanced = $this->ReadPropertyBoolean('CreateAdvanced');
        $pos = 10;
        foreach ($this->GetVariableMap() as $key => $def) {
            [$name, $type, $profile, $divisor, $isAdvanced] = $def;

            if ($isAdvanced && !$advanced) {
                continue;
            }
            if (!isset($values[$key])) {
                continue;
            }
            $raw = $values[$key];
            if ($raw === 'd' || $raw === 'h') {
                continue;
            }

            $this->MaintainVariable($key, $this->Translate($name), $type, $profile, $pos++, true);

            // Bedienbare Parameter als Standardaktion freischalten (Review-konform)
            if (in_array($key, $this->GetActionKeys(), true)) {
                $this->EnableAction($key);
            }

            $this->SetValueSafe($key, $this->ConvertValue($raw, $type, $divisor));
        }
    }

    private function SetValueSafe(string $ident, $value)
    {
        if ($value === null) {
            return;
        }
        $vid = @$this->GetIDForIdent($ident);
        if ($vid !== false) {
            $this->SetValue($ident, $value);
        }
    }

    private function ConvertValue($raw, int $type, int $divisor)
    {
        switch ($type) {
            case VARIABLETYPE_BOOLEAN: return (bool) intval($raw);
            case VARIABLETYPE_INTEGER: return intval(intval($raw) / max(1, $divisor));
            case VARIABLETYPE_FLOAT:   return round(floatval($raw) / max(1, $divisor), 2);
            case VARIABLETYPE_STRING:  return strval($raw);
            default:                   return null;
        }
    }

    // ========================================================
    // HTTP / API
    // ========================================================

    /**
     * Aufruf der Daten-API. Liefert das decodierte JSON oder false.
     */
    private function ApiRequest(string $method, string $path, string $token, ?array $json = null)
    {
        $device = $this->ReadAttributeString('DeviceID');
        if ($device === '') {
            $device = bin2hex(random_bytes(8));
            $this->WriteAttributeString('DeviceID', $device);
        }

        $headers = [
            'Authorization: Bearer ' . $token,
            'x-dabcs-auth: ' . self::APP_AUTH,
            'x-dabcs-device: ' . $device,
        ];
        $body = null;
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            $body = json_encode($json);
        }

        $rsp  = $this->HttpRequest(curl_init(), $method, self::API_BASE . $path, $body, $headers);
        $data = json_decode($rsp['body'], true);
        $res  = $data['res'] ?? 'OK';
        $denied = in_array(strtoupper((string) ($data['code'] ?? '')), ['FORBIDDEN', 'WRONGCREDENTIAL'], true);

        if ($rsp['code'] === 401 || ($res === 'ERROR' && $denied)) {
            // Nur das Access-Token verwerfen; der nächste Lauf erneuert es
            $this->WriteAttributeString('AccessToken', '');
        }
        if ($rsp['code'] < 200 || $rsp['code'] >= 300 || !in_array($res, ['OK', 'SCHEDULED'], true)
            || ($method === 'GET' && !is_array($data))) {
            return $this->Fail(203, 'Failed to fetch device status');
        }
        return is_array($data) ? $data : [];
    }

    private function SsoRequest(string $method, string $url, ?array $form, $ch = null): array
    {
        $headers = $form === null ? [] : ['Content-Type: application/x-www-form-urlencoded'];
        return $this->HttpRequest($ch ?? curl_init(), $method, $url, $form === null ? null : http_build_query($form), $headers);
    }

    /**
     * Folgt Weiterleitungen bewusst nicht: Der Login endet auf einer App-URL.
     */
    private function HttpRequest($ch, string $method, string $url, ?string $body, array $headers): array
    {
        $location = '';
        $options = [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_COOKIEFILE     => '', // Cookies im Handle merken
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$location) {
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_HTTPHEADER     => array_merge([
                'User-Agent: ' . self::USER_AGENT,
                'Cache-Control: no-store, no-cache, max-age=0',
            ], $headers),
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body ?? '';
        } else {
            $options[CURLOPT_HTTPGET] = true;
        }
        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $code     = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
        if ($response === false || $code >= 400) {
            // URL ohne Query, damit keine Sitzungsdaten im Debug landen
            $this->SendDebug('HTTP Error', "HTTP {$code} bei " . strtok($url, '?') . ': ' . curl_error($ch), 0);
        }
        return ['code' => $response === false ? 0 : $code, 'body' => (string) $response, 'location' => $location];
    }

    // ========================================================
    // VARIABLEN-MAPPING
    // Key => [Name, Typ, Profil, Divisor, Erweitert]
    // ========================================================

    private function GetVariableMap(): array
    {
        return [
            // Betriebswerte
            'VP_PressureBar'               => ['Current Pressure',       VARIABLETYPE_FLOAT,   'DABEsy.Pressure',   10, false],
            'SP_SetpointPressureBar'       => ['Setpoint Pressure',      VARIABLETYPE_FLOAT,   'DABEsy.Setpoint',   10, false],
            'VF_FlowLiter'                 => ['Flow Rate',              VARIABLETYPE_FLOAT,   'DABEsy.Flow',        1, false],
            'PO_OutputPower'               => ['Output Power',           VARIABLETYPE_INTEGER, '~Watt',              1, false],
            'C1_PumpPhaseCurrent'          => ['Pump Current',           VARIABLETYPE_FLOAT,   'DABEsy.Ampere',     10, false],
            'RS_RotatingSpeed'             => ['Rotating Speed',         VARIABLETYPE_INTEGER, 'DABEsy.RPM',         1, false],
            'SV_SupplyVoltage'             => ['Supply Voltage',         VARIABLETYPE_INTEGER, '~Volt',              1, false],
            'TE_HeatsinkTemperatureC'      => ['Heatsink Temperature',   VARIABLETYPE_FLOAT,   '~Temperature',      10, false],

            // Zähler & Statistik
            'FCt_Total_Delivered_Flow_mc'  => ['Total Flow',             VARIABLETYPE_FLOAT,   'DABEsy.FlowTotal', 1000, false],
            'FCp_Partial_Delivered_Flow_mc'=> ['Partial Flow',           VARIABLETYPE_FLOAT,   'DABEsy.FlowTotal', 1000, true],
            'TotalEnergy'                  => ['Total Energy',           VARIABLETYPE_FLOAT,   'DABEsy.kWh',         10, false],
            'PartialEnergy'                => ['Partial Energy',         VARIABLETYPE_FLOAT,   'DABEsy.kWh',         10, true],
            'StartNumber'                  => ['Start Count',            VARIABLETYPE_INTEGER, '',                   1, true],
            'SO_PowerOnSeconds'            => ['Power-On Time',          VARIABLETYPE_INTEGER, 'DABEsy.Hours',    3600, false],
            'SO_PumpRunSeconds'            => ['Pump Run Time',          VARIABLETYPE_INTEGER, 'DABEsy.Hours',    3600, false],
            'Saving'                       => ['Energy Saving',          VARIABLETYPE_INTEGER, '~Intensity.100',     1, true],

            // Status & Fehler
            'SystemStatus'                 => ['System Status',          VARIABLETYPE_INTEGER, '',                   1, false],
            'RunningPumpsNumber'           => ['Running Pumps',          VARIABLETYPE_INTEGER, '',                   1, true],
            'FaultPumpsNumber'             => ['Faulted Pumps',          VARIABLETYPE_INTEGER, '',                   1, false],
            'InverterOnlineNumber'         => ['Inverters Online',       VARIABLETYPE_INTEGER, '',                   1, true],
            'Error1'                       => ['Error 1',                VARIABLETYPE_INTEGER, '',                   1, true],
            'Error2'                       => ['Error 2',                VARIABLETYPE_INTEGER, '',                   1, true],
            'Error3'                       => ['Error 3',                VARIABLETYPE_INTEGER, '',                   1, true],

            // Konfiguration
            'RP_PressureFallToRestartBar'  => ['Restart Pressure Drop',  VARIABLETYPE_FLOAT,   'DABEsy.Pressure',   10, true],
            'RM_MaximumSpeed'              => ['Maximum Speed',          VARIABLETYPE_INTEGER, 'DABEsy.RPM',         1, true],
            'TB_DryRunDetectTime'          => ['Dry Run Detect Time',    VARIABLETYPE_INTEGER, 'DABEsy.Seconds',     1, true],
            'AE_AntiLock'                  => ['Anti-Lock',              VARIABLETYPE_BOOLEAN, '~Switch',            1, true],
            'AF_AntiFreeze'                => ['Anti-Freeze',            VARIABLETYPE_BOOLEAN, '~Switch',            1, true],
            'AY_AntiCycling'               => ['Anti-Cycling',           VARIABLETYPE_INTEGER, 'DABEsy.AntiCycling', 1, true],
            'EK_LowPressEnable'            => ['Low Pressure Protection', VARIABLETYPE_INTEGER, 'DABEsy.LowPress',   1, true],
            'PumpDisable'                  => ['Pump Disable',           VARIABLETYPE_INTEGER, 'DABEsy.PumpDisable', 1, true],

            // Power Shower / Sleep Mode
            'PowerShowerCommand'           => ['Power Shower Command',   VARIABLETYPE_INTEGER, 'DABEsy.PowerShower', 1, true],
            'PowerShowerPressureBar'       => ['Power Shower Pressure',  VARIABLETYPE_FLOAT,   'DABEsy.Pressure',   10, true],
            'SleepModeEnable'              => ['Sleep Mode Active',      VARIABLETYPE_BOOLEAN, '~Switch',            1, true],
            'SleepModePressureBar'         => ['Sleep Mode Pressure',    VARIABLETYPE_FLOAT,   'DABEsy.Pressure',   10, true],

            // Netzwerk / System
            'SignLevel'                    => ['WiFi Signal',            VARIABLETYPE_INTEGER, 'DABEsy.Signal',      1, true],
            'CpuLoad'                      => ['CPU Load',               VARIABLETYPE_INTEGER, '~Intensity.100',     1, true],
        ];
    }

    // ========================================================
    // VARIABLENPROFILE
    // ========================================================

    private function RegisterProfiles()
    {
        $this->CreateProfile('DABEsy.Pressure',  VARIABLETYPE_FLOAT,   '', ' bar',   1, 0, 8,    0.1, 'Gauge');
        $this->CreateProfile('DABEsy.Setpoint',  VARIABLETYPE_FLOAT,   '', ' bar',   1, 1, 5.5,  0.1, 'Gauge');
        $this->CreateProfile('DABEsy.Flow',      VARIABLETYPE_FLOAT,   '', ' l/min', 1, 0, 0,    0.1, 'Drops');
        $this->CreateProfile('DABEsy.FlowTotal', VARIABLETYPE_FLOAT,   '', ' m³',    1, 0, 0,    0.1, 'Drops');
        $this->CreateProfile('DABEsy.kWh',       VARIABLETYPE_FLOAT,   '', ' kWh',   1, 0, 0,    0.1, 'EnergyProduction');
        $this->CreateProfile('DABEsy.RPM',       VARIABLETYPE_INTEGER, '', ' RPM',   0, 0, 7000, 1,   'Gear');
        $this->CreateProfile('DABEsy.Ampere',    VARIABLETYPE_FLOAT,   '', ' A',     1, 0, 0,    0.1, 'Electricity');
        $this->CreateProfile('DABEsy.Signal',    VARIABLETYPE_INTEGER, '', ' %',     0, 0, 100,  1,   'Network');
        $this->CreateProfile('DABEsy.Seconds',   VARIABLETYPE_INTEGER, '', ' s',     0, 0, 0,    1,   'Clock');
        $this->CreateProfile('DABEsy.Hours',     VARIABLETYPE_INTEGER, '', ' h',     0, 0, 0,    1,   'Clock');

        // Enum-Profile mit Klartext-Beschriftung
        $this->CreateEnumProfile('DABEsy.PowerShower', 'Shower', [
            [0, $this->Translate('Off'),   -1],
            [1, $this->Translate('Start'), 0x00AA00],
            [2, $this->Translate('Stop'),  0xAA0000],
        ]);
        $this->CreateEnumProfile('DABEsy.AntiCycling', 'Repeat', [
            [0, $this->Translate('Disabled'), -1],
            [1, $this->Translate('Enabled'),  0x00AA00],
            [2, $this->Translate('Smart'),    0x0088FF],
        ]);
        $this->CreateEnumProfile('DABEsy.LowPress', 'Gauge', [
            [0, $this->Translate('Disabled'),  -1],
            [1, $this->Translate('Automatic'), 0x00AA00],
            [2, $this->Translate('Manual'),    0x0088FF],
        ]);
        $this->CreateEnumProfile('DABEsy.PumpDisable', 'Power', [
            [0, $this->Translate('Off'),      -1],
            [1, $this->Translate('Enabled'),  0x00AA00],
            [2, $this->Translate('Disabled'), 0xAA0000],
        ]);
    }

    /**
     * Erstellt ein Integer-Profil mit Wert-Assoziationen (Klartext + Farbe).
     * $assocs: Array aus [Wert, Text, Farbe]
     */
    private function CreateEnumProfile(string $name, string $icon, array $assocs)
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileIcon($name, $icon);
        foreach ($assocs as $a) {
            IPS_SetVariableProfileAssociation($name, $a[0], $a[1], '', $a[2]);
        }
    }

    private function CreateProfile(string $name, int $type, string $prefix, string $suffix, int $digits, float $min, float $max, float $step, string $icon)
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileText($name, $prefix, $suffix);
        if ($type === VARIABLETYPE_FLOAT) {
            IPS_SetVariableProfileDigits($name, $digits);
        }
        IPS_SetVariableProfileValues($name, $min, $max, $step);
        IPS_SetVariableProfileIcon($name, $icon);
    }
}
