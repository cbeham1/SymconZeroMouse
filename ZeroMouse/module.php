<?php

declare(strict_types=1);

/**
 * ZeroMOUSE – AI prey detection for microchip cat flaps (add-on) and the ZeroMOUSE cat flap, via the manufacturer cloud.
 *
 * There is no official API. The cloud interface follows the unofficial Home Assistant integration
 * https://github.com/JoergWall/zeromouse-homeassistant (MIT license, Copyright (c) 2026 JoergWall), reconstructed from the app:
 *  - AWS Cognito user pool (USER_SRP_AUTH, REFRESH_TOKEN_AUTH), identity pool for the event images (S3, SigV4)
 *  - AppSync GraphQL: listFlapByOwnerID, listEventbyDeviceChrono (header Authorization: <AccessToken>)
 *  - REST /DEV: GET/PATCH /device-shadow/?deviceID=, PATCH /block-modes/?deviceID=, GET /statistics/{id} (header auth-token: <IdToken>)
 * The manufacturer can change the backend at any time.
 *
 * Works together with (all optional): SureFlap Connect (name of the cat), Message List (Meldungszentrale) and
 * Info Announcements Gateway (spoken announcement). Offers the announcement interface ZMOUSE_GetAnnouncement.
 */
class ZeroMouse extends IPSModule
{
    private const STATUS_NO_CREDENTIALS = 201;
    private const STATUS_LOGIN_FAILED = 202;
    private const STATUS_CONNECTION = 203;

    private const REGION = 'eu-central-1';
    private const USER_POOL = 'eu-central-1_LS6CKN0t1';
    private const CLIENT_ID = '7pdec0rbivg5hg8u3pke4veg0f';
    private const IDENTITY_POOL = 'eu-central-1:2b2f7d40-d6f9-474e-a06b-6441c4059601';
    private const GRAPHQL = 'https://f36gc6o7jnewxe37dhn3fochza.appsync-api.eu-central-1.amazonaws.com/graphql';
    private const REST = 'https://4oj9bcxedi.execute-api.eu-central-1.amazonaws.com/DEV';
    private const IMAGE_HOST = 'mbr-ptf-images-eu-central-1-dev.s3.eu-central-1.amazonaws.com';

    // RFC 3526 3072-bit group (as used by AWS Amplify), g = 2
    private const N_HEX = 'FFFFFFFFFFFFFFFFC90FDAA22168C234C4C6628B80DC1CD129024E088A67CC74020BBEA63B139B22514A08798E3404DD'
        . 'EF9519B3CD3A431B302B0A6DF25F14374FE1356D6D51C245E485B576625E7EC6F44C42E9A637ED6B0BFF5CB6F406B7ED'
        . 'EE386BFB5A899FA5AE9F24117C4B1FE649286651ECE45B3DC2007CB8A163BF0598DA48361C55D39A69163FA8FD24CF5F'
        . '83655D23DCA3AD961C62F356208552BB9ED529077096966D670C354E4ABC9804F1746C08CA18217C32905E462E36CE3B'
        . 'E39E772C180E86039B2783A2EC07A28FB5C55DF06F4C52C9DE2BCBF6955817183995497CEA956AE515D2261898FA0510'
        . '15728E5A8AAAC42DAD33170D04507A33A85521ABDF1CBA64ECFB850458DBEF0A8AEA71575D060C7DB3970F85A6E1E4C7'
        . 'ABF5AE8CDB0933D71E8C94E04A25619DCEE3D2261AD2EE6BF12FFA06D98A0864D87602733EC86A64521F2B18177B200C'
        . 'BBE117577A615D6C770988C0BAD946E208E24FA074E5AB3143DB5BFCE0FD108E4B82D120A93AD2CAFFFFFFFFFFFFFFFF';

    private const SUREFLAP_MODULE = '{93FE79DE-D3A8-4AF3-B6FE-BB9A9D66D184}';
    private const MESSAGE_MODULE = '{FC797F57-A6D7-4515-A937-4C2678FB9B57}';
    private const GATEWAY_MODULE = '{50DEABB2-DEC7-4478-AEC3-226C5C6C8138}';

    // event classification (classification_byNet) => [text, group]
    private const CLASSES = [
        'prey'        => ['Prey detected', 'prey'],
        'clean'       => ['No prey', 'clean'],
        'early'       => ['No prey', 'clean'],
        'undecidable' => ['Undecidable', 'undecidable'],
        'late'        => ['Undecidable', 'undecidable'],
        'unknown'     => ['Undecidable', 'undecidable'],
        'out'         => ['Went out', 'out'],
        'hand'        => ['Hand / test', 'hand'],
        'test'        => ['Hand / test', 'hand'],
        'free'        => ['Free passage', 'clean']
    ];
    private const UNDECIDABLE_MODES = [0 => 'Smart', 1 => 'Always open', 2 => 'Always block'];
    private const PREY_BLOCK_TIMES = [10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600];
    private const ENTRY_MODES = [0 => 'Free entry', 1 => 'Block prey', 2 => 'Face detection', 3 => 'Locked'];
    private const EXIT_MODES = [0 => 'Open', 1 => 'Locked', 2 => 'Time based'];

    private const MAX_BACKOFF = 900;
    private const FRESH = 900;          // only events younger than 15 min are reported
    private const STATISTICS_EVERY = 1800;
    private const CAT_OUTSIDE_MAX = 86400;
    private const DEVICE_EVERY = 3600;
    private const FAILURES_REPORT = 10;
    private const KEEP_EVENTS = 30;
    private const HISTORY_IMAGES = 5;    // photos of the newest events for the strip in the tile
    private const SERIES_FRAMES = 30;    // max. frames of the time lapse per event
    private const SERIES_PER_UPDATE = 40; // max. frames downloaded per update

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Username', '');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyInteger('UpdateInterval', 60);
        $this->RegisterPropertyBoolean('IntegratedFlap', false);
        $this->RegisterPropertyInteger('SureFlapInstance', 0);
        $this->RegisterPropertyInteger('MessageInstance', 0);
        $this->RegisterPropertyBoolean('MessagePrey', true);
        $this->RegisterPropertyBoolean('MessageOffline', true);
        $this->RegisterPropertyInteger('OfflineMinutes', 10);
        $this->RegisterPropertyInteger('AnnounceInstance', 0);
        $this->RegisterPropertyString('AnnounceText', $this->Translate('Attention: {cat} has brought prey. The flap stays locked.'));
        $this->RegisterPropertyBoolean('AnnounceOffline', false);
        $this->RegisterPropertyBoolean('LoadImages', true);
        $this->RegisterPropertyInteger('TileTheme', 0);
        $this->RegisterPropertyString('DisplayName', '');
        $this->RegisterPropertyInteger('NotifyScript', 0);
        // push notification (tap opens the tile with the photo), optionally via a script (e.g. a central push limiter)
        $this->RegisterPropertyInteger('PushVisualization', 0);
        $this->RegisterPropertyInteger('PushScript', 0);
        $this->RegisterPropertyBoolean('PushOffline', true);
        // wrong credentials (e.g. password changed in the app): message + push once
        $this->RegisterPropertyBoolean('ReportLogin', true);
        // night mode: no spoken announcements between NightFrom and NightTo
        $this->RegisterPropertyBoolean('NightMode', false);
        $this->RegisterPropertyString('NightFrom', '22:00');
        $this->RegisterPropertyString('NightTo', '06:30');
        // SureFlap: "only out" for some minutes after prey
        $this->RegisterPropertyBoolean('FlapLock', false);
        $this->RegisterPropertyInteger('FlapLockMinutes', 30);
        // power watch: switches the power supply of the ZeroMOUSE back on
        $this->RegisterPropertyInteger('PowerVariable', 0);

        $this->RegisterAttributeString('Tokens', '{}');
        $this->RegisterAttributeString('Aws', '{}');
        $this->RegisterAttributeString('Device', '{}');
        $this->RegisterAttributeString('Shadow', '{}');
        $this->RegisterAttributeString('Events', '[]');
        $this->RegisterAttributeInteger('Processed', 0);
        $this->RegisterAttributeInteger('Failures', 0);
        $this->RegisterAttributeString('LastError', '');
        $this->RegisterAttributeInteger('LastStatistics', 0);
        $this->RegisterAttributeInteger('LastUpdate', 0);
        $this->RegisterAttributeInteger('AuthBlockedUntil', 0);
        $this->RegisterAttributeBoolean('OfflineReported', false);
        $this->RegisterAttributeBoolean('CloudReported', false);
        $this->RegisterAttributeBoolean('LoginReported', false);
        $this->RegisterAttributeInteger('ImageVersion', 0);
        $this->RegisterAttributeString('ImageEvents', '{}');
        $this->RegisterAttributeString('PreyLog', '[]');
        $this->RegisterAttributeString('Monthly', '[]');
        $this->RegisterAttributeString('FlapRestore', '{}');
        $this->RegisterAttributeString('PowerSwitches', '[]');
        $this->RegisterTimer('FlapRestore', 0, 'ZMOUSE_RestoreFlap($_IPS[\'TARGET\']);');

        $this->RegisterTimer('Update', 0, 'ZMOUSE_Update($_IPS[\'TARGET\']);');

        // the instance itself is a tile of the tile visualization (HTML-SDK)
        $this->SetVisualizationType(1);
    }

    public function Destroy(): void
    {
        // photos of the strip are plain files (no media objects)
        foreach ($this->History() as $entry) {
            if (($entry['f'] ?? '') !== '') {
                @unlink(IPS_GetKernelDir() . $entry['f']);
            }
        }
        foreach ($this->SeriesList() as $id => $entry) {
            $this->DeleteSeries((string) $id, $entry['f']);
        }
        parent::Destroy();
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        $this->RegisterProfiles();
        $integrated = $this->ReadPropertyBoolean('IntegratedFlap');
        $this->RegisterVariableBoolean('Online', $this->Translate('Online'), 'ZMOUSE.Online', 1);
        $this->RegisterVariableInteger('OnlineSince', $this->Translate('Online state since'), '~UnixTimestamp', 2);
        $this->RegisterVariableString('LastEvent', $this->Translate('Last event'), '', 3);
        $this->RegisterVariableInteger('LastEventTime', $this->Translate('Last event at'), '~UnixTimestamp', 4);
        $this->RegisterVariableString('LastCat', $this->Translate('Last cat'), '', 5);
        $this->RegisterVariableInteger('PreyToday', $this->Translate('Prey today'), 'ZMOUSE.Count', 6);
        $this->RegisterVariableInteger('LastPreyTime', $this->Translate('Last prey at'), '~UnixTimestamp', 7);
        $this->RegisterVariableInteger('PreyMonth', $this->Translate('Prey this month'), 'ZMOUSE.Count', 8);
        $this->RegisterVariableInteger('InToday', $this->Translate('Entries today'), 'ZMOUSE.Count', 9);
        $this->RegisterVariableInteger('OutToday', $this->Translate('Exits today'), 'ZMOUSE.Count', 10);
        $this->RegisterVariableBoolean('PreyBlock', $this->Translate('Prey block'), '~Switch', 20);
        $this->EnableAction('PreyBlock');
        $this->RegisterVariableInteger('Undecidable', $this->Translate('When undecidable'), 'ZMOUSE.Undecidable', 21);
        $this->EnableAction('Undecidable');
        $this->RegisterVariableInteger('PreyBlockTime', $this->Translate('Lock time after prey'), 'ZMOUSE.BlockTime', 22);
        $this->EnableAction('PreyBlockTime');
        $this->MaintainVariable('EntryMode', $this->Translate('Entry'), VARIABLETYPE_INTEGER, 'ZMOUSE.Entry', 23, $integrated);
        $this->MaintainVariable('ExitMode', $this->Translate('Exit'), VARIABLETYPE_INTEGER, 'ZMOUSE.Exit', 24, $integrated);
        if ($integrated) {
            $this->EnableAction('EntryMode');
            $this->EnableAction('ExitMode');
        }
        $announce = $this->GatewayOk();
        $this->MaintainVariable('AnnouncePrey', $this->Translate('Announce prey'), VARIABLETYPE_BOOLEAN, '~Switch', 25, $announce);
        if ($announce) {
            $this->EnableAction('AnnouncePrey');
            $id = $this->GetIDForIdent('AnnouncePrey');
            if (IPS_GetVariable($id)['VariableUpdated'] === 0) {
                $this->SetValue('AnnouncePrey', true);
            }
        }
        // message on prey: switchable in the tile when a message list is selected (start value from the property)
        $message = $this->MessageListOk();
        $this->MaintainVariable('MessagePrey', $this->Translate('Prey message'), VARIABLETYPE_BOOLEAN, '~Switch', 26, $message);
        if ($message) {
            $this->EnableAction('MessagePrey');
            if (IPS_GetVariable($this->GetIDForIdent('MessagePrey'))['VariableUpdated'] === 0) {
                $this->SetValue('MessagePrey', $this->ReadPropertyBoolean('MessagePrey'));
            }
        }
        // push on prey: switchable in the tile when a visualization or script is selected
        $push = $this->PushOk();
        $this->MaintainVariable('PushPrey', $this->Translate('Push on prey'), VARIABLETYPE_BOOLEAN, '~Switch', 27, $push);
        if ($push) {
            $this->EnableAction('PushPrey');
            if (IPS_GetVariable($this->GetIDForIdent('PushPrey'))['VariableUpdated'] === 0) {
                $this->SetValue('PushPrey', true);
            }
        }
        // power watch: react at once when the power supply is switched off
        foreach ($this->GetMessageList() as $sender => $messages) {
            if (in_array(VM_UPDATE, $messages, true)) {
                $this->UnregisterMessage($sender, VM_UPDATE);
            }
        }
        $power = $this->ReadPropertyInteger('PowerVariable');
        if ($power > 0 && IPS_VariableExists($power)) {
            $this->RegisterMessage($power, VM_UPDATE);
        }
        $this->RegisterVariableString('Device', $this->Translate('Device'), '', 30);
        $this->RegisterVariableInteger('LastUpdate', $this->Translate('Last update'), '~UnixTimestamp', 31);

        if ($this->ReadPropertyString('Username') === '' || $this->ReadPropertyString('Password') === '') {
            $this->SetTimerInterval('Update', 0);
            $this->SetStatus(self::STATUS_NO_CREDENTIALS);
            $this->UpdateTile();
            return;
        }
        // credentials may have changed -> new login
        $this->WriteAttributeString('Tokens', '{}');
        $this->WriteAttributeString('Aws', '{}');
        $this->WriteAttributeInteger('AuthBlockedUntil', 0);
        $this->WriteAttributeInteger('Failures', 0);
        $this->SetStatus(IS_ACTIVE);
        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->SetTimerInterval('Update', 2000);
        }
        $this->UpdateTile();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        if ($Message === VM_UPDATE && $SenderID === $this->ReadPropertyInteger('PowerVariable') && ($Data[0] ?? null) === false) {
            $this->PowerOn($this->Translate('power supply was switched off'));
        }
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $device = json_decode($this->ReadAttributeString('Device'), true) ?: [];
        $found = $device === [] ? '–' : ($device['name'] ?? '?') . ' (' . $this->Translate('Firmware') . ' ' . ($device['fw'] ?? '?') . ', ID ' . ($device['id'] ?? '?') . ')';
        $form['actions'][] = ['type' => 'Label', 'caption' => $this->Translate('Found') . ': ' . $found];
        $cats = array_values($device['cats'] ?? []);
        if ($cats !== []) {
            $form['actions'][] = ['type' => 'Label', 'caption' => $this->Translate('Cat profiles of the app') . ': ' . implode(', ', $cats)];
        }
        $error = $this->ReadAttributeString('LastError');
        if ($error !== '') {
            $form['actions'][] = ['type' => 'Label', 'caption' => $this->Translate('Last error') . ': ' . $error];
        }
        return (string) json_encode($form);
    }

    public function GetVisualizationTile(): string
    {
        $json = json_encode($this->TileData(true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
        return str_replace('/*__DATA__*/null', (string) $json, (string) file_get_contents(__DIR__ . '/tile.html'));
    }

    public function RequestAction($Ident, $Value): void
    {
        switch ($Ident) {
            case 'Update':
                $this->Update();
                return;
            case 'PreyBlock':
                $this->SetPreyBlock((bool) $Value);
                return;
            case 'Undecidable':
                $this->SetUndecidableMode((int) $Value);
                return;
            case 'PreyBlockTime':
                $this->SetPreyBlockTime((int) $Value);
                return;
            case 'EntryMode':
                $this->SetEntryMode((int) $Value);
                return;
            case 'ExitMode':
                $this->SetExitMode((int) $Value);
                return;
            case 'Series':
                $this->SendSeries((string) $Value);
                return;
            case 'AnnouncePrey':
            case 'MessagePrey':
            case 'PushPrey':
                $this->SetValue($Ident, (bool) $Value);
                $this->UpdateTile();
                return;
        }
        throw new Exception('Invalid ident ' . $Ident);
    }

    /**
     * Reads device state, events and statistics from the cloud (timer). Returns false on error.
     */
    public function Update(): bool
    {
        if ($this->GetStatus() === self::STATUS_NO_CREDENTIALS) {
            return false;
        }
        $semaphore = 'ZMOUSE_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphore, 0)) {
            return false;
        }
        try {
            $this->Refresh();
            $this->WriteAttributeInteger('Failures', 0);
            $this->WriteAttributeString('LastError', '');
            $this->WriteAttributeInteger('LastUpdate', time());
            $this->SetValue('LastUpdate', time());
            if ($this->ReadAttributeBoolean('CloudReported')) {
                $this->WriteAttributeBoolean('CloudReported', false);
                $this->Message($this->Translate('Cloud reachable again') . ' [OK]', 0, 86400);
            }
            if ($this->ReadAttributeBoolean('LoginReported')) {
                $this->WriteAttributeBoolean('LoginReported', false);
                $text = $this->Translate('Login to the ZeroMOUSE cloud works again');
                if ($this->ReadPropertyBoolean('ReportLogin')) {
                    $this->Message($text . ' [OK]', 0, 86400);
                }
                $this->Script('login_ok', $text, '', time());
            }
            if ($this->GetStatus() !== IS_ACTIVE) {
                $this->SetStatus(IS_ACTIVE);
            }
            $this->SetTimerInterval('Update', max(30, $this->ReadPropertyInteger('UpdateInterval')) * 1000);
            $ok = true;
        } catch (Throwable $e) {
            $failures = $this->ReadAttributeInteger('Failures') + 1;
            $this->WriteAttributeInteger('Failures', $failures);
            $this->WriteAttributeString('LastError', date('d.m. H:i') . ' ' . $e->getMessage());
            if ($failures === 1 || $failures % 30 === 0) {
                $this->LogMessage($e->getMessage(), KL_WARNING);
            }
            $login = $e->getCode() === self::STATUS_LOGIN_FAILED;
            $this->SetStatus($login ? self::STATUS_LOGIN_FAILED : self::STATUS_CONNECTION);
            if ($login && !$this->ReadAttributeBoolean('LoginReported')) {
                $this->WriteAttributeBoolean('LoginReported', true);
                $text = $this->Translate('Login to the ZeroMOUSE cloud failed – password changed? Please enter the new credentials in the instance. NO prey detection.');
                $this->LogMessage($text . ' ' . $e->getMessage(), KL_ERROR);
                if ($this->ReadPropertyBoolean('ReportLogin')) {
                    $this->Message($text . ' [' . $this->Translate('FAULT') . ']', 1, 7 * 86400);
                    if ($this->PushOk()) {
                        $this->Push($text);
                    }
                }
                $this->Script('login_failed', $text, '', time());
            }
            if ($failures >= self::FAILURES_REPORT && !$this->ReadAttributeBoolean('CloudReported')) {
                $this->WriteAttributeBoolean('CloudReported', true);
                $this->Message(sprintf($this->Translate('Cloud not reachable for %d updates – prey detection state unknown.'), $failures) . ' [' . $this->Translate('FAULT') . ']', 1, 7 * 86400);
            }
            // back off: interval, doubled per failure, max. 15 min
            $interval = max(30, $this->ReadPropertyInteger('UpdateInterval'));
            $this->SetTimerInterval('Update', min(self::MAX_BACKOFF, $interval * (2 ** min(5, $failures - 1))) * 1000);
            $ok = false;
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
        $this->UpdateTile();
        return $ok;
    }

    /** Prey block on/off (the add-on blocks the microchip flap after prey). */
    public function SetPreyBlock(bool $Enabled): bool
    {
        return $this->Shadow(['rfid' => ['blockEnabled' => $Enabled ? 1 : 0]], 'PreyBlock', $Enabled);
    }

    /** Behaviour when the result is undecidable: 0 smart, 1 always open, 2 always block. */
    public function SetUndecidableMode(int $Mode): bool
    {
        if (!isset(self::UNDECIDABLE_MODES[$Mode])) {
            throw new Exception('Invalid mode ' . $Mode);
        }
        return $this->Shadow(['system' => ['undecidableMode' => $Mode]], 'Undecidable', $Mode);
    }

    /** Lock time after prey in seconds (10, 15, 30, 60, 120, 300, 600, 900, 1800, 3600). */
    public function SetPreyBlockTime(int $Seconds): bool
    {
        if (!in_array($Seconds, self::PREY_BLOCK_TIMES, true)) {
            throw new Exception('Invalid time ' . $Seconds);
        }
        return $this->Shadow(['proximity' => ['irPreyEventTime' => $Seconds]], 'PreyBlockTime', $Seconds);
    }

    /** Only ZeroMOUSE cat flap: entry 0 free, 1 block prey, 2 face detection, 3 locked. */
    public function SetEntryMode(int $Mode): bool
    {
        if (!isset(self::ENTRY_MODES[$Mode])) {
            throw new Exception('Invalid mode ' . $Mode);
        }
        return $this->Rest('PATCH', '/block-modes/?deviceID=' . rawurlencode($this->DeviceId()), ['blockModeIn' => $Mode], 'EntryMode', $Mode);
    }

    /** Only ZeroMOUSE cat flap: exit 0 open, 1 locked, 2 time based (times of the app). */
    public function SetExitMode(int $Mode): bool
    {
        if (!isset(self::EXIT_MODES[$Mode])) {
            throw new Exception('Invalid mode ' . $Mode);
        }
        $system = $this->ShadowState()['system'] ?? [];
        $open = (int) ($system['kkzmOutOpenAt'] ?? 0);
        $close = (int) ($system['kkzmOutCloseAt'] ?? 0);
        if ($open === 0 && $close === 0) {
            [$open, $close] = [540, 1080];
        }
        return $this->Rest('PATCH', '/block-modes/?deviceID=' . rawurlencode($this->DeviceId()), ['blockModeOut' => $Mode, 'outOpenAt' => $open, 'outCloseAt' => $close], 'ExitMode', $Mode);
    }

    /** Sets the SureFlap back to the lock mode it had before the prey (timer; only if it is still "only out"). */
    public function RestoreFlap(): bool
    {
        $this->SetTimerInterval('FlapRestore', 0);
        $restore = json_decode($this->ReadAttributeString('FlapRestore'), true) ?: [];
        $this->WriteAttributeString('FlapRestore', '{}');
        $instance = $this->ReadPropertyInteger('SureFlapInstance');
        if (!isset($restore['id']) || !$this->SureFlapOk()) {
            $this->UpdateTile();
            return false;
        }
        $current = $this->FlapModes()[(int) $restore['id']] ?? null;
        $ok = false;
        if ($current === 2) {
            try {
                $ok = (bool) SUREFLAP_SetLockMode($instance, (int) $restore['id'], (int) $restore['mode']);
            } catch (Throwable $e) {
                $this->LogMessage('SureFlap: ' . $e->getMessage(), KL_WARNING);
            }
            $this->LogMessage(sprintf($this->Translate('SureFlap lock mode restored after prey: %s'), $ok ? 'OK' : $this->Translate('failed')), $ok ? KL_MESSAGE : KL_WARNING);
        } else {
            $this->LogMessage($this->Translate('SureFlap lock mode was changed in the meantime – not restored'), KL_MESSAGE);
        }
        $this->UpdateTile();
        return $ok;
    }

    /** Tests the login and returns the device found. */
    public function TestLogin(): string
    {
        try {
            $this->WriteAttributeString('Tokens', '{}');
            $this->WriteAttributeInteger('AuthBlockedUntil', 0);
            $device = $this->LoadDevice($this->Tokens());
            $this->Update();
            return $this->Translate('Login OK') . ': ' . $device['name'] . ' (' . $this->Translate('Firmware') . ' ' . $device['fw'] . ')';
        } catch (Throwable $e) {
            return $this->Translate('Login failed') . ': ' . $e->getMessage();
        }
    }

    /**
     * Announcement interface v1 (for announcement modules such as "Info Announcements"):
     * device offline (alert), prey today / in the last 24 h in the morning (notice), prey block switched off (notice), data outdated (notice).
     * Returns JSON {"version":1,"source","items":[{"topic","text","severity","reason"}]}.
     */
    public function GetAnnouncement(string $Context): string
    {
        $items = [];
        $last = $this->ReadAttributeInteger('LastUpdate');
        if ($last > 0 && time() - $last > $this->StaleAfter()) {
            $items[] = ['topic' => 'stale', 'severity' => 1, 'reason' => '',
                'text'          => sprintf($this->Translate('ZeroMOUSE: no update since %s.'), $this->When($last))];
        }
        if ($last > 0 && $this->GetValue('Online') === false) {
            $items[] = ['topic' => 'offline', 'severity' => 2, 'reason' => $this->Translate('ZeroMOUSE offline'),
                'text'          => sprintf($this->Translate('ZeroMOUSE has been offline since %s – no prey detection.'), $this->When((int) $this->GetValue('OnlineSince')))];
        }
        if ($last > 0 && $this->GetValue('PreyBlock') === false) {
            $items[] = ['topic' => 'block', 'severity' => 1, 'reason' => '', 'text' => $this->Translate('ZeroMOUSE: the prey block is switched off.')];
        }
        $from = $Context === 'morning' ? time() - 86400 : mktime(0, 0, 0);
        $prey = array_values(array_filter($this->Events(), fn ($e) => $e['g'] === 'prey' && $e['t'] >= $from));
        if ($prey !== []) {
            $newest = $prey[0];
            $count = count($prey);
            $who = $newest['cat'] !== '' ? $newest['cat'] : $this->Translate('a cat');
            $period = $this->Translate($Context === 'morning' ? 'in the last 24 hours' : 'today');
            $text = $count === 1
                ? sprintf($this->Translate('ZeroMOUSE: prey blocked once %s – %s at %s.'), $period, $who, $this->When($newest['t']))
                : sprintf($this->Translate('ZeroMOUSE: prey blocked %d times %s – last %s at %s.'), $count, $period, $who, $this->When($newest['t']));
            $items[] = ['topic' => 'prey', 'severity' => 1, 'reason' => '', 'text' => $text];
        }
        return (string) json_encode(['version' => 1, 'source' => IPS_GetName($this->InstanceID), 'items' => $items], JSON_UNESCAPED_UNICODE);
    }

    /** Last state as JSON (device, shadow, events) for own scripts. */
    public function GetState(): string
    {
        return (string) json_encode(['device' => json_decode($this->ReadAttributeString('Device'), true) ?: [], 'state' => $this->ShadowState(),
            'connected'                       => $this->GetValue('Online'), 'events' => $this->Events()], JSON_UNESCAPED_UNICODE);
    }

    // ---------------------------------------------------------------- update

    private function Refresh(): void
    {
        $tokens = $this->Tokens();
        $device = json_decode($this->ReadAttributeString('Device'), true) ?: [];
        if (($device['id'] ?? '') === '' || time() - (int) ($device['read'] ?? 0) > self::DEVICE_EVERY) {
            $device = $this->LoadDevice($tokens);
        }
        $path = '/?deviceID=' . rawurlencode((string) $device['id']);

        // device state (AWS IoT shadow)
        $shadow = $this->Call($tokens, 'GET', '/device-shadow' . $path);
        if (is_array($shadow)) {
            foreach (['shadow', 'data', 'body'] as $key) {
                if (!isset($shadow['state']) && isset($shadow[$key])) {
                    $shadow = is_string($shadow[$key]) ? (json_decode($shadow[$key], true) ?: []) : $shadow[$key];
                }
            }
            $this->WriteAttributeString('Shadow', (string) json_encode($shadow));
            $this->ApplyShadow($shadow);
        }
        // power watch: also check at every update (a missed change, e.g. after a restart)
        $power = $this->ReadPropertyInteger('PowerVariable');
        if ($power > 0 && IPS_VariableExists($power) && GetValue($power) === false) {
            $this->PowerOn($this->Translate('power supply was off'));
        }

        // events, newest first, pages back to the start of the day (max. 4 × 50)
        $today = mktime(0, 0, 0);
        $events = [];
        $next = null;
        for ($page = 0; $page < 4; $page++) {
            $data = $this->GraphQL($tokens, 'query listEventbyDeviceChrono($deviceID: String!, $sortDirection: ModelSortDirection, $limit: Int, $nextToken: String) {
  listEventbyDeviceChrono(deviceID: $deviceID, sortDirection: $sortDirection, limit: $limit, nextToken: $nextToken) {
    items { eventID eventTime createdAt isDeleted classification_byNet catClusterId catClusterId_byUser titleImageIndex images { imageIndex } }
    nextToken
  }
}', ['deviceID' => (string) $device['id'], 'sortDirection' => 'DESC', 'limit' => 50, 'nextToken' => $next]);
            $part = $data['listEventbyDeviceChrono'] ?? [];
            $older = false;
            foreach (array_filter($part['items'] ?? []) as $item) {
                if (!empty($item['isDeleted'])) {
                    continue;
                }
                $time = $this->Time($item['eventTime'] ?? null) ?? $this->Time($item['createdAt'] ?? null) ?? 0;
                $item['_t'] = $time;
                $events[] = $item;
                if ($time < $today) {
                    $older = true;
                }
            }
            $next = $part['nextToken'] ?? null;
            if ($older || $next === null || $next === '') {
                break;
            }
        }
        $this->ApplyEvents($tokens, $device, $events);

        // monthly statistics
        if (time() - $this->ReadAttributeInteger('LastStatistics') > self::STATISTICS_EVERY) {
            $statistics = $this->Call($tokens, 'GET', '/statistics/' . rawurlencode((string) $device['id']));
            $list = $statistics['stats']['prey_monthly'] ?? $statistics['prey_monthly'] ?? [];
            $month = 0;
            $monthly = [];
            foreach ((array) $list as $row) {
                $period = (string) ($row['period'] ?? '');
                if (preg_match('/^\d{4}-\d{2}$/', $period)) {
                    $monthly[$period] = (int) ($row['value'] ?? 0);
                }
                if ($period === date('Y-m')) {
                    $month = (int) ($row['value'] ?? 0);
                }
            }
            if ($monthly !== []) {
                ksort($monthly);
                $this->WriteAttributeString('Monthly', (string) json_encode(array_slice($monthly, -24, null, true)));
            }
            $this->SetValueIfChanged('PreyMonth', $month);
            $this->WriteAttributeInteger('LastStatistics', time());
        }
    }

    private function LoadDevice(array $tokens): array
    {
        $data = $this->GraphQL($tokens, 'query listFlapByOwnerID($ownerID: String!, $limit: Int, $nextToken: String) {
  listFlapByOwnerID(ownerID: $ownerID, limit: $limit, nextToken: $nextToken) {
    items { deviceID name model verMajor verMinor verRevision eventCount catClusters { id name allowEntry } }
    nextToken
  }
}', ['ownerID' => $tokens['sub'], 'limit' => 100, 'nextToken' => null]);
        $items = array_values(array_filter($data['listFlapByOwnerID']['items'] ?? []));
        if ($items === []) {
            throw new Exception($this->Translate('No ZeroMOUSE device found in the account'));
        }
        $item = $items[0];
        $cats = [];
        foreach ((array) ($item['catClusters'] ?? []) as $cluster) {
            if (isset($cluster['id']) && trim((string) ($cluster['name'] ?? '')) !== '') {
                $cats[(string) $cluster['id']] = trim((string) $cluster['name']);
            }
        }
        $device = ['id' => (string) $item['deviceID'], 'name' => (string) ($item['name'] ?? 'ZeroMOUSE'),
            'fw'        => ($item['verMajor'] ?? '?') . '.' . ($item['verMinor'] ?? '?') . '.' . ($item['verRevision'] ?? '?'),
            'model'     => (string) ($item['model'] ?? ''), 'cats' => $cats, 'read' => time(), 'count' => count($items)];
        $this->WriteAttributeString('Device', (string) json_encode($device, JSON_UNESCAPED_UNICODE));
        $this->SetValueIfChanged('Device', $device['name'] . ' · ' . $this->Translate('Firmware') . ' ' . $device['fw']);
        return $device;
    }

    private function ApplyShadow(array $shadow): void
    {
        $reported = $shadow['state']['reported'] ?? [];
        $desired = $shadow['state']['desired'] ?? [];
        // desired first: a change from Symcon or the app shows at once
        $value = fn (string $area, string $field) => $desired[$area][$field] ?? $reported[$area][$field] ?? null;
        if (($v = $value('rfid', 'blockEnabled')) !== null) {
            $this->SetValueIfChanged('PreyBlock', (bool) $v);
        }
        if (($v = $value('system', 'undecidableMode')) !== null) {
            $this->SetValueIfChanged('Undecidable', (int) $v);
        }
        if (($v = $value('proximity', 'irPreyEventTime')) !== null) {
            $this->SetValueIfChanged('PreyBlockTime', (int) $v);
        }
        if ($this->ReadPropertyBoolean('IntegratedFlap')) {
            if (($v = $value('system', 'kkzmBlockModeIn')) !== null) {
                $this->SetValueIfChanged('EntryMode', (int) $v);
            }
            if (($v = $value('system', 'kkzmBlockModeOut')) !== null) {
                $this->SetValueIfChanged('ExitMode', (int) $v);
            }
        }
        if (isset($shadow['connectivity']['connected'])) {
            $online = (bool) $shadow['connectivity']['connected'];
            $since = $this->Time($shadow['connectivity']['timestamp'] ?? null) ?? time();
            $this->SetValueIfChanged('Online', $online);
            $this->SetValueIfChanged('OnlineSince', $since);
            $this->CheckOffline($online, $since);
        }
    }

    private function CheckOffline(bool $online, int $since): void
    {
        $reported = $this->ReadAttributeBoolean('OfflineReported');
        if (!$online && !$reported && time() - $since >= max(1, $this->ReadPropertyInteger('OfflineMinutes')) * 60) {
            $this->WriteAttributeBoolean('OfflineReported', true);
            $text = sprintf($this->Translate('offline since %s – NO prey detection. Please check power supply and WiFi.'), $this->When($since));
            if ($this->ReadPropertyBoolean('MessageOffline')) {
                $this->Message($text . ' [' . $this->Translate('OFFLINE') . ']', 1, 7 * 86400);
            }
            if ($this->ReadPropertyBoolean('AnnounceOffline')) {
                $this->Say(sprintf($this->Translate('Attention: ZeroMOUSE has been offline since %s.'), $this->When($since)));
            }
            if ($this->ReadPropertyBoolean('PushOffline') && $this->PushOk()) {
                $this->Push($text);
            }
            $this->Script('offline', $text, '', $since);
            $this->LogMessage('Offline ' . $this->When($since), KL_WARNING);
        } elseif ($online && $reported) {
            $this->WriteAttributeBoolean('OfflineReported', false);
            $text = sprintf($this->Translate('online again since %s – prey detection active'), $this->When($since));
            if ($this->ReadPropertyBoolean('MessageOffline')) {
                $this->Message($text . ' [' . $this->Translate('ONLINE') . ']', 0, 86400);
            }
            $this->Script('online', $text, '', $since);
        }
    }

    private function ApplyEvents(array $tokens, array $device, array $events): void
    {
        $today = mktime(0, 0, 0);
        $processed = $this->ReadAttributeInteger('Processed');
        $known = [];
        foreach ($this->Events() as $e) {
            $known[$e['id']] = $e;
        }
        $list = [];
        $prey = $in = $out = 0;
        foreach ($events as $item) {
            $class = (string) ($item['classification_byNet'] ?? '');
            $group = self::CLASSES[$class][1] ?? 'undecidable';
            $id = (string) ($item['eventID'] ?? '');
            $time = (int) $item['_t'];
            $images = array_column((array) ($item['images'] ?? []), 'imageIndex');
            // image candidates: title image of the app, then from the middle of the series outwards (the first frames are often overexposed)
            $images = array_map('intval', $images);
            sort($images);
            $series = array_values(array_unique($images));
            $middle = $images === [] ? 0 : $images[intdiv(count($images), 2)];
            usort($images, fn ($a, $b) => abs($a - $middle) <=> abs($b - $middle));
            if (isset($item['titleImageIndex'])) {
                array_unshift($images, (int) $item['titleImageIndex']);
            }
            $images = array_values(array_unique($images));
            $image = $images === [] ? -1 : $images[0];
            // cat: profile of the ZeroMOUSE app, otherwise SureFlap Connect (only when the event is new)
            $cat = $known[$id]['cat'] ?? null;
            if ($cat === null) {
                $cluster = (string) ($item['catClusterId_byUser'] ?? $item['catClusterId'] ?? '');
                $cat = $device['cats'][$cluster] ?? ($processed > 0 && $time > $processed ? $this->CatFromSureFlap($group, $time) : '');
            }
            $list[] = ['id' => $id, 't' => $time, 'c' => $class, 'g' => $group, 'cat' => $cat, 'img' => $image, 'imgs' => array_slice($images, 0, 4), 'all' => $series];
            if ($time >= $today) {
                if ($group === 'prey') {
                    $prey++;
                }
                if ($group === 'out') {
                    $out++;
                } elseif ($group !== 'hand') {
                    $in++;
                }
            }
        }
        // keep older events of the cache (beyond today's pages) for the list in the tile
        foreach ($known as $id => $e) {
            if (!in_array($id, array_column($list, 'id'), true)) {
                $list[] = $e;
            }
        }
        usort($list, fn ($a, $b) => $b['t'] <=> $a['t']);
        $list = array_slice($list, 0, self::KEEP_EVENTS);
        $this->WriteAttributeString('Events', (string) json_encode($list, JSON_UNESCAPED_UNICODE));

        // prey log for the statistics (per cat, per time of day), kept for two years
        $log = json_decode($this->ReadAttributeString('PreyLog'), true) ?: [];
        $byId = [];
        foreach ($log as $i => $entry) {
            $byId[$entry['id']] = $i;
        }
        $changed = false;
        foreach ($list as $e) {
            if ($e['g'] !== 'prey' || $e['id'] === '') {
                continue;
            }
            if (!isset($byId[$e['id']])) {
                $log[] = ['id' => $e['id'], 't' => $e['t'], 'cat' => $e['cat']];
                $changed = true;
            } elseif ($log[$byId[$e['id']]]['cat'] === '' && $e['cat'] !== '') {
                $log[$byId[$e['id']]]['cat'] = $e['cat'];
                $changed = true;
            }
        }
        if ($changed) {
            $log = array_values(array_filter($log, fn ($entry) => $entry['t'] > time() - 2 * 366 * 86400));
            usort($log, fn ($a, $b) => $a['t'] <=> $b['t']);
            $this->WriteAttributeString('PreyLog', (string) json_encode(array_slice($log, -1000), JSON_UNESCAPED_UNICODE));
        }

        $this->SetValueIfChanged('PreyToday', $prey);
        $this->SetValueIfChanged('InToday', $in);
        $this->SetValueIfChanged('OutToday', $out);
        if ($list !== []) {
            $newest = $list[0];
            $this->SetValueIfChanged('LastEvent', $this->ClassText($newest['c']));
            $this->SetValueIfChanged('LastEventTime', $newest['t']);
            $this->SetValueIfChanged('LastCat', $newest['cat']);
        }
        $lastPrey = null;
        foreach ($list as $e) {
            if ($e['g'] === 'prey') {
                $lastPrey = $e;
                break;
            }
        }
        if ($lastPrey !== null) {
            $this->SetValueIfChanged('LastPreyTime', $lastPrey['t']);
        }

        // images: newest event and newest prey
        if ($this->ReadPropertyBoolean('LoadImages')) {
            $this->LoadHistory($tokens, (string) $device['id'], $list);
            if ($list !== []) {
                $this->LoadImage($tokens, (string) $device['id'], $list[0], 'EventImage', $this->Translate('Last event image'));
            }
            if ($lastPrey !== null) {
                $this->LoadImage($tokens, (string) $device['id'], $lastPrey, 'PreyImage', $this->Translate('Last prey image'));
            }
        }

        // report new prey (not at the first update, only fresh events)
        if ($processed > 0) {
            foreach (array_reverse($list) as $e) {
                if ($e['t'] > $processed && $e['g'] === 'prey' && $e['t'] > time() - self::FRESH) {
                    $this->ReportPrey($e);
                }
            }
        }
        $newest = $list === [] ? 0 : (int) $list[0]['t'];
        $this->WriteAttributeInteger('Processed', max($processed, $newest, $processed === 0 ? time() - 60 : 0));

        // time lapse last: the download must not delay the prey report
        if ($this->ReadPropertyBoolean('LoadImages')) {
            $this->LoadSeries($tokens, (string) $device['id'], $list, $lastPrey);
        }
    }

    private function ReportPrey(array $event): void
    {
        $cat = $event['cat'] !== '' ? $event['cat'] : $this->Translate('a cat');
        $time = date('H:i', $event['t']);
        $text = sprintf($this->Translate('%s brought prey at %s – flap blocked.'), $cat, $time);
        if ($this->ReadPropertyBoolean('FlapLock')) {
            $until = $this->LockFlap();
            if ($until > 0) {
                $text .= ' ' . sprintf($this->Translate('SureFlap "only out" until %s.'), date('H:i', $until));
            }
        }
        $this->LogMessage($text, KL_NOTIFY);
        if ($this->PushOk() && $this->GetValue('PushPrey') === true) {
            $this->Push($text);
        }
        if ($this->MessageListOk() && $this->GetValue('MessagePrey') === true) {
            $this->Message($text . ' [' . $this->Translate('PREY') . ']', 4, 2 * 86400);
        }
        if ($this->GatewayOk() && $this->GetValue('AnnouncePrey') === true) {
            $this->Say(str_replace(['{cat}', '{time}'], [$cat, $time], $this->ReadPropertyString('AnnounceText')));
        }
        $this->Script('prey', $text, $event['cat'], $event['t']);
    }

    /** Name of the cat from SureFlap Connect: blocked events -> pets outside, passages -> pet whose location changed around the event. */
    private function CatFromSureFlap(string $group, int $time): string
    {
        $instance = $this->ReadPropertyInteger('SureFlapInstance');
        if ($instance <= 0 || !IPS_InstanceExists($instance) || !function_exists('SUREFLAP_GetState')) {
            return '';
        }
        try {
            $state = json_decode((string) SUREFLAP_GetState($instance), true) ?: [];
        } catch (Throwable $e) {
            return '';
        }
        $names = [];
        foreach ($state['pets'] ?? [] as $pet) {
            $where = (int) ($pet['where'] ?? 0);
            $since = (int) ($pet['since'] ?? 0);
            $near = $since > 0 && abs($since - $time) <= 300;
            // pets outside for more than 24 h (e.g. missing or deceased) are not assigned
            $outside = $where === 2 && $since > 0 && $since <= $time + 60 && $time - $since <= self::CAT_OUTSIDE_MAX;
            if (in_array($group, ['prey', 'undecidable'], true) ? $outside : (($group === 'out') === ($where === 2) && $near)) {
                $names[] = (string) $pet['name'];
            }
        }
        return implode(' ' . $this->Translate('or') . ' ', $names);
    }

    // ---------------------------------------------------------------- partners

    private function Message(string $text, int $category, int $expires): void
    {
        $instance = $this->ReadPropertyInteger('MessageInstance');
        if ($instance > 0 && IPS_InstanceExists($instance) && function_exists('MZ_AddMessage')) {
            try {
                MZ_AddMessage($instance, IPS_GetName($this->InstanceID), $text, $category, $expires, true, $this->InstanceID);
            } catch (Throwable $e) {
                $this->LogMessage('Message: ' . $e->getMessage(), KL_WARNING);
            }
        }
    }

    private function Say(string $text): void
    {
        if (!$this->GatewayOk() || !function_exists('INFOG_Say')) {
            return;
        }
        if ($this->IsNight()) {
            $this->LogMessage($this->Translate('Night mode: no announcement') . ' – ' . $text, KL_MESSAGE);
            return;
        }
        try {
            INFOG_Say($this->ReadPropertyInteger('AnnounceInstance'), $text);
        } catch (Throwable $e) {
            $this->LogMessage('Announcement: ' . $e->getMessage(), KL_WARNING);
        }
    }

    private function Script(string $event, string $text, string $cat, int $time): void
    {
        $script = $this->ReadPropertyInteger('NotifyScript');
        if ($script > 0 && IPS_ScriptExists($script)) {
            IPS_RunScriptEx($script, ['EVENT' => $event, 'TEXT' => $text, 'CAT' => $cat, 'TIME' => $time, 'INSTANCE' => $this->InstanceID]);
        }
    }

    private function MessageListOk(): bool
    {
        $instance = $this->ReadPropertyInteger('MessageInstance');
        return $instance > 0 && IPS_InstanceExists($instance);
    }

    private function GatewayOk(): bool
    {
        $instance = $this->ReadPropertyInteger('AnnounceInstance');
        return $instance > 0 && IPS_InstanceExists($instance) && IPS_GetInstance($instance)['ModuleInfo']['ModuleID'] === self::GATEWAY_MODULE;
    }

    private function PushOk(): bool
    {
        $script = $this->ReadPropertyInteger('PushScript');
        $visualization = $this->ReadPropertyInteger('PushVisualization');
        return ($script > 0 && IPS_ScriptExists($script)) || ($visualization > 0 && IPS_InstanceExists($visualization));
    }

    /** Push notification; tapping it opens the tile of this instance (photo). With a push script the script sends it. */
    private function Push(string $text): void
    {
        $title = trim($this->ReadPropertyString('DisplayName'));
        if ($title === '') {
            $title = IPS_GetName($this->InstanceID);
        }
        $visualization = $this->ReadPropertyInteger('PushVisualization');
        $script = $this->ReadPropertyInteger('PushScript');
        try {
            if ($script > 0 && IPS_ScriptExists($script)) {
                IPS_RunScriptEx($script, ['VISU' => $visualization, 'TITLE' => $title, 'TEXT' => $text, 'ICON' => 'Warning',
                    'TARGET'                     => $this->InstanceID, 'INSTANCE' => $this->InstanceID, 'EVENT' => 'push']);
            } elseif ($visualization > 0 && IPS_InstanceExists($visualization) && function_exists('VISU_PostNotification')) {
                @VISU_PostNotification($visualization, $title, $text, 'Warning', $this->InstanceID);
            }
        } catch (Throwable $e) {
            $this->LogMessage('Push: ' . $e->getMessage(), KL_WARNING);
        }
    }

    private function IsNight(): bool
    {
        if (!$this->ReadPropertyBoolean('NightMode')) {
            return false;
        }
        $minutes = function (string $time): ?int
        {
            return preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $m) ? ((int) $m[1] * 60 + (int) $m[2]) % 1440 : null;
        };
        $from = $minutes($this->ReadPropertyString('NightFrom'));
        $to = $minutes($this->ReadPropertyString('NightTo'));
        if ($from === null || $to === null || $from === $to) {
            return false;
        }
        $now = (int) date('G') * 60 + (int) date('i');
        return $from < $to ? ($now >= $from && $now < $to) : ($now >= $from || $now < $to);
    }

    private function SureFlapOk(): bool
    {
        $instance = $this->ReadPropertyInteger('SureFlapInstance');
        return $instance > 0 && IPS_InstanceExists($instance) && function_exists('SUREFLAP_GetState') && function_exists('SUREFLAP_SetLockMode');
    }

    /** Lock modes of the SureFlap cat flaps: device ID => mode (0 open, 1 only in, 2 only out, 3 locked). */
    private function FlapModes(): array
    {
        try {
            $state = json_decode((string) SUREFLAP_GetState($this->ReadPropertyInteger('SureFlapInstance')), true) ?: [];
        } catch (Throwable $e) {
            return [];
        }
        $modes = [];
        foreach ($state['devices'] ?? [] as $device) {
            if (isset($device['id'], $device['lock'])) {
                $modes[(int) $device['id']] = (int) $device['lock'];
            }
        }
        return $modes;
    }

    /** After prey: SureFlap "only out" for FlapLockMinutes, then back to the previous mode. Returns the end time or 0. */
    private function LockFlap(): int
    {
        if (!$this->SureFlapOk()) {
            return 0;
        }
        $restore = json_decode($this->ReadAttributeString('FlapRestore'), true) ?: [];
        $modes = $this->FlapModes();
        $id = isset($restore['id']) ? (int) $restore['id'] : (int) (array_key_first($modes) ?? 0);
        if ($id === 0 || !isset($modes[$id])) {
            return 0;
        }
        $minutes = max(1, $this->ReadPropertyInteger('FlapLockMinutes'));
        $until = time() + $minutes * 60;
        if (!isset($restore['id'])) {
            if ($modes[$id] === 2 || $modes[$id] === 3) {
                return 0; // already "only out" or locked: nothing to do, nothing to restore
            }
            try {
                if (!SUREFLAP_SetLockMode($this->ReadPropertyInteger('SureFlapInstance'), $id, 2)) {
                    return 0;
                }
            } catch (Throwable $e) {
                $this->LogMessage('SureFlap: ' . $e->getMessage(), KL_WARNING);
                return 0;
            }
            $restore = ['id' => $id, 'mode' => $modes[$id]];
        }
        $restore['until'] = $until;
        $this->WriteAttributeString('FlapRestore', (string) json_encode($restore));
        $this->SetTimerInterval('FlapRestore', $minutes * 60 * 1000);
        return $until;
    }

    /** Power watch: switches the power supply back on (max. 5 times per hour). */
    private function PowerOn(string $reason): void
    {
        $variable = $this->ReadPropertyInteger('PowerVariable');
        if ($variable <= 0 || !IPS_VariableExists($variable)) {
            return;
        }
        $switches = array_values(array_filter(json_decode($this->ReadAttributeString('PowerSwitches'), true) ?: [], fn ($t) => $t > time() - 3600));
        if (count($switches) >= 5) {
            if (count($switches) === 5) {
                $switches[] = time();
                $this->WriteAttributeString('PowerSwitches', (string) json_encode($switches));
                $this->Message($this->Translate('Power supply of the ZeroMOUSE was switched off 5 times within an hour – power watch paused for this hour.') . ' [' . $this->Translate('FAULT') . ']', 1, 7 * 86400);
            }
            return;
        }
        $switches[] = time();
        $this->WriteAttributeString('PowerSwitches', (string) json_encode($switches));
        try {
            RequestAction($variable, true);
            $ok = true;
        } catch (Throwable $e) {
            $ok = false;
            $this->LogMessage('Power watch: ' . $e->getMessage(), KL_WARNING);
        }
        $text = sprintf($this->Translate('Power watch: %s – switched on again.'), $reason) . ($ok ? '' : ' ' . $this->Translate('Switching failed!'));
        $this->LogMessage($text, KL_WARNING);
        $this->Message($text . ' [' . $this->Translate('POWER') . ']', 1, 2 * 86400);
    }

    /** Statistics for the tile: prey per month (cloud, otherwise own log), per hour and per cat (own log). */
    private function PreyStatistics(): array
    {
        $log = json_decode($this->ReadAttributeString('PreyLog'), true) ?: [];
        $cloud = json_decode($this->ReadAttributeString('Monthly'), true) ?: [];
        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $key = date('Y-m', mktime(0, 0, 0, (int) date('n') - $i, 1));
            $months[$key] = $cloud[$key] ?? null;
        }
        $own = array_fill_keys(array_keys($months), 0);
        $hours = array_fill(0, 24, 0);
        $cats = [];
        foreach ($log as $entry) {
            $key = date('Y-m', (int) $entry['t']);
            if (isset($own[$key])) {
                $own[$key]++;
            }
            $hours[(int) date('G', (int) $entry['t'])]++;
            $name = (string) $entry['cat'] !== '' ? (string) $entry['cat'] : '?';
            $cats[$name] = ($cats[$name] ?? 0) + 1;
        }
        $list = [];
        foreach ($months as $key => $value) {
            $list[] = [$key, $value ?? $own[$key]];
        }
        arsort($cats);
        $catList = [];
        foreach ($cats as $name => $count) {
            $catList[] = [$name, $count];
        }
        return ['months' => $list, 'hours' => $hours, 'cats' => $catList, 'logged' => count($log), 'since' => $log === [] ? 0 : (int) $log[0]['t']];
    }

    // ---------------------------------------------------------------- commands

    private function Shadow(array $desired, string $ident, $value): bool
    {
        return $this->Rest('PATCH', '/device-shadow/?deviceID=' . rawurlencode($this->DeviceId()), $desired, $ident, $value);
    }

    private function Rest(string $method, string $path, array $body, string $ident, $value): bool
    {
        $previous = $this->GetValue($ident);
        $this->SetValue($ident, $value);
        $this->UpdateTile();
        try {
            $this->Call($this->Tokens(), $method, $path, $body);
        } catch (Throwable $e) {
            $this->SetValue($ident, $previous);
            $text = $this->Translate('Command failed') . ' (' . $ident . '): ' . $e->getMessage();
            $this->WriteAttributeString('LastError', date('d.m. H:i') . ' ' . $text);
            $this->LogMessage($text, KL_ERROR);
            $this->UpdateTile();
            echo $text;
            return false;
        }
        // keep the cached shadow in step (tile, next update reads it again)
        $shadow = json_decode($this->ReadAttributeString('Shadow'), true) ?: [];
        if (strpos($path, '/device-shadow') === 0) {
            $shadow['state']['desired'] = array_replace_recursive($shadow['state']['desired'] ?? [], $body);
            $this->WriteAttributeString('Shadow', (string) json_encode($shadow));
        }
        $this->LogMessage($ident . ' -> ' . json_encode($value), KL_MESSAGE);
        $this->UpdateTile();
        return true;
    }

    private function DeviceId(): string
    {
        $device = json_decode($this->ReadAttributeString('Device'), true) ?: [];
        if (($device['id'] ?? '') === '') {
            $device = $this->LoadDevice($this->Tokens());
        }
        return (string) $device['id'];
    }

    private function ShadowState(): array
    {
        $shadow = json_decode($this->ReadAttributeString('Shadow'), true) ?: [];
        return array_replace_recursive($shadow['state']['reported'] ?? [], $shadow['state']['desired'] ?? []);
    }

    // ---------------------------------------------------------------- images (S3, SigV4)

    private function LoadImage(array $tokens, string $deviceId, array $event, string $ident, string $name): void
    {
        $done = json_decode($this->ReadAttributeString('ImageEvents'), true) ?: [];
        if ((($done[$ident] ?? '') === $event['id'] && ($done['v'] ?? 0) === 2) || $event['img'] < 0) {
            return;
        }
        $done[$ident] = $event['id'];
        $done['v'] = 2;
        $this->WriteAttributeString('ImageEvents', (string) json_encode($done));
        // photo already in the strip: no second download
        $image = '';
        foreach ($this->History() as $entry) {
            if ($entry['id'] === $event['id'] && $entry['f'] !== '') {
                $image = (string) @file_get_contents(IPS_GetKernelDir() . $entry['f']);
            }
        }
        if ($image === '') {
            $image = $this->FetchImage($tokens, $deviceId, $event);
        }
        if ($image === '') {
            return;
        }
        $media = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($media === false) {
            $media = IPS_CreateMedia(MEDIATYPE_IMAGE);
            IPS_SetParent($media, $this->InstanceID);
            IPS_SetIdent($media, $ident);
            IPS_SetName($media, $name);
            IPS_SetPosition($media, $ident === 'EventImage' ? 40 : 41);
            IPS_SetMediaFile($media, 'media/zeromouse_' . $this->InstanceID . '_' . strtolower($ident) . '.jpg', false);
        }
        IPS_SetMediaContent($media, base64_encode($image));
        IPS_SendMediaEvent($media);
        $this->WriteAttributeInteger('ImageVersion', $this->ReadAttributeInteger('ImageVersion') + 1);
    }

    /** Downloads the photo of an event: up to 4 frames, the first one with content (a uniform, overexposed frame compresses to a few KB), otherwise the largest. */
    private function FetchImage(array $tokens, string $deviceId, array $event): string
    {
        $image = '';
        try {
            $aws = $this->AwsCredentials($tokens);
            foreach ($event['imgs'] ?? [$event['img']] as $index) {
                $key = 'private/' . $aws['identity'] . '/devices/' . $deviceId . '/events/' . $event['id'] . '/images/' . $index . '.jpg';
                $candidate = $this->S3Get($aws, $key);
                if (strlen($candidate) > strlen($image)) {
                    $image = $candidate;
                }
                if (strlen($image) > 12000) {
                    break;
                }
            }
        } catch (Throwable $e) {
            $this->LogMessage('Image: ' . $e->getMessage(), KL_WARNING);
        }
        return $image;
    }

    /** Photos of the newest events with images for the strip in the tile (files in media/, each event is downloaded only once). */
    private function LoadHistory(array $tokens, string $deviceId, array $list): void
    {
        $old = [];
        foreach ($this->History() as $entry) {
            $old[$entry['id']] = $entry;
        }
        $new = [];
        $changed = false;
        foreach ($list as $event) {
            if (count($new) >= self::HISTORY_IMAGES) {
                break;
            }
            if (($event['img'] ?? -1) < 0 || $event['id'] === '') {
                continue;
            }
            if (isset($old[$event['id']])) {
                $new[] = $old[$event['id']];
                unset($old[$event['id']]);
                continue;
            }
            // also kept when the download fails: no new attempt every minute
            $file = '';
            $image = $this->FetchImage($tokens, $deviceId, $event);
            if ($image !== '') {
                $file = 'media/zeromouse_' . $this->InstanceID . '_h_' . substr(md5($event['id']), 0, 12) . '.jpg';
                if (@file_put_contents(IPS_GetKernelDir() . $file, $image) === false) {
                    $file = '';
                }
            }
            $new[] = ['id' => $event['id'], 'f' => $file];
            $changed = true;
        }
        foreach ($old as $entry) {
            if ($entry['f'] !== '') {
                @unlink(IPS_GetKernelDir() . $entry['f']);
            }
            $changed = true;
        }
        if ($changed) {
            $done = json_decode($this->ReadAttributeString('ImageEvents'), true) ?: [];
            $done['h'] = $new;
            $this->WriteAttributeString('ImageEvents', (string) json_encode($done));
            $this->WriteAttributeInteger('ImageVersion', $this->ReadAttributeInteger('ImageVersion') + 1);
        }
    }

    /** Photos of the strip [{id, f}], kept in the attribute ImageEvents (key h). */
    private function History(): array
    {
        return (json_decode($this->ReadAttributeString('ImageEvents'), true) ?: [])['h'] ?? [];
    }

    /** Photos of the strip as data URIs, newest first: [[event id, data URI], …]. */
    private function HistoryData(): array
    {
        $result = [];
        foreach ($this->History() as $entry) {
            $content = $entry['f'] === '' ? '' : (string) @file_get_contents(IPS_GetKernelDir() . $entry['f']);
            if ($content !== '') {
                $result[] = [$entry['id'], 'data:image/jpeg;base64,' . base64_encode($content)];
            }
        }
        return $result;
    }

    /**
     * Downloads all frames of the events in the strip and of the last prey (time lapse in the tile, files in media/).
     * Frames missing in the cloud are tried again as long as the event is fresh.
     */
    private function LoadSeries(array $tokens, string $deviceId, array $list, ?array $lastPrey): void
    {
        $wanted = $lastPrey !== null ? [$lastPrey['id']] : [];
        $wanted = array_merge($wanted, array_column($this->History(), 'id'));
        $old = $this->SeriesList();
        $new = [];
        $budget = self::SERIES_PER_UPDATE;
        foreach ($list as $event) {
            $id = (string) $event['id'];
            if ($id === '' || !in_array($id, $wanted, true)) {
                continue;
            }
            $entry = $old[$id] ?? ['f' => [], 'done' => false];
            unset($old[$id]);
            // events cached by an older version have no frame list
            $frames = $event['all'] ?? [];
            if (count($frames) > self::SERIES_FRAMES) {
                // evenly spread, the last frame is always included
                $step = (count($frames) - 1) / (self::SERIES_FRAMES - 1);
                $frames = array_map(fn ($i) => $frames[(int) round($i * $step)], range(0, self::SERIES_FRAMES - 1));
            }
            if (!$entry['done'] && $frames !== []) {
                $complete = true;
                foreach (array_diff($frames, $entry['f']) as $index) {
                    if ($budget <= 0) {
                        $complete = false;
                        break;
                    }
                    $budget--;
                    try {
                        $aws = $this->AwsCredentials($tokens);
                        $image = $this->S3Get($aws, 'private/' . $aws['identity'] . '/devices/' . $deviceId . '/events/' . $id . '/images/' . $index . '.jpg');
                    } catch (Throwable $e) {
                        // network: go on with the next update
                        $this->SendDebug('Series', $e->getMessage(), 0);
                        $complete = false;
                        $budget = 0;
                        break;
                    }
                    if ($image !== '' && @file_put_contents(IPS_GetKernelDir() . $this->SeriesFile($id, $index), $image) !== false) {
                        $entry['f'][] = $index;
                    }
                }
                sort($entry['f']);
                $entry['done'] = $complete && $event['t'] < time() - self::FRESH;
            }
            $new[$id] = $entry;
        }
        foreach ($old as $id => $entry) {
            $this->DeleteSeries((string) $id, $entry['f']);
        }
        if ($new !== $this->SeriesList()) {
            $done = json_decode($this->ReadAttributeString('ImageEvents'), true) ?: [];
            $done['s'] = $new;
            $this->WriteAttributeString('ImageEvents', (string) json_encode($done));
        }
    }

    /** Time lapse per event {id: {f: [frame, …], done}}, kept in the attribute ImageEvents (key s). */
    private function SeriesList(): array
    {
        return (json_decode($this->ReadAttributeString('ImageEvents'), true) ?: [])['s'] ?? [];
    }

    private function SeriesFile(string $id, int $index): string
    {
        return 'media/zeromouse_' . $this->InstanceID . '_s_' . substr(md5($id), 0, 12) . '_' . $index . '.jpg';
    }

    private function DeleteSeries(string $id, array $frames): void
    {
        foreach ($frames as $index) {
            @unlink(IPS_GetKernelDir() . $this->SeriesFile($id, (int) $index));
        }
    }

    /** Sends the frames of one event to the tile (requested by the tile when the event is shown). */
    private function SendSeries(string $id): void
    {
        $entry = $this->SeriesList()[$id] ?? null;
        if ($entry === null) {
            return;
        }
        $frames = [];
        foreach ($entry['f'] as $index) {
            $content = (string) @file_get_contents(IPS_GetKernelDir() . $this->SeriesFile($id, (int) $index));
            if ($content !== '') {
                $frames[] = 'data:image/jpeg;base64,' . base64_encode($content);
            }
        }
        $this->UpdateVisualizationValue((string) json_encode(['series' => ['id' => $id, 'n' => count($entry['f']), 'frames' => $frames]], JSON_UNESCAPED_SLASHES));
    }

    private function AwsCredentials(array $tokens): array
    {
        $aws = json_decode($this->ReadAttributeString('Aws'), true) ?: [];
        if (($aws['expires'] ?? 0) > time() + 300) {
            return $aws;
        }
        $logins = ['cognito-idp.' . self::REGION . '.amazonaws.com/' . self::USER_POOL => $tokens['id']];
        $identity = (string) ($aws['identity'] ?? '');
        if ($identity === '') {
            $identity = (string) ($this->Aws('cognito-identity', 'AWSCognitoIdentityService.GetId', ['IdentityPoolId' => self::IDENTITY_POOL, 'Logins' => $logins])['IdentityId'] ?? '');
        }
        $result = $this->Aws('cognito-identity', 'AWSCognitoIdentityService.GetCredentialsForIdentity', ['IdentityId' => $identity, 'Logins' => $logins]);
        $c = $result['Credentials'] ?? [];
        if ($identity === '' || empty($c['AccessKeyId'])) {
            throw new Exception('No AWS credentials');
        }
        $aws = ['identity' => $identity, 'key' => $c['AccessKeyId'], 'secret' => $c['SecretKey'], 'token' => $c['SessionToken'],
            'expires'      => (int) ($c['Expiration'] ?? time() + 3000)];
        $this->WriteAttributeString('Aws', (string) json_encode($aws));
        return $aws;
    }

    private function S3Get(array $aws, string $key): string
    {
        $path = '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $date = gmdate('Ymd\THis\Z');
        $day = substr($date, 0, 8);
        $payload = hash('sha256', '');
        $headers = ['host' => self::IMAGE_HOST, 'x-amz-content-sha256' => $payload, 'x-amz-date' => $date, 'x-amz-security-token' => $aws['token']];
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= $k . ':' . trim($v) . "\n";
        }
        $signed = implode(';', array_keys($headers));
        $request = "GET\n" . $path . "\n\n" . $canonicalHeaders . "\n" . $signed . "\n" . $payload;
        $scope = $day . '/' . self::REGION . '/s3/aws4_request';
        $toSign = "AWS4-HMAC-SHA256\n" . $date . "\n" . $scope . "\n" . hash('sha256', $request);
        $k = hash_hmac('sha256', $day, 'AWS4' . $aws['secret'], true);
        $k = hash_hmac('sha256', self::REGION, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $signature = hash_hmac('sha256', $toSign, $k);
        $list = ['Authorization: AWS4-HMAC-SHA256 Credential=' . $aws['key'] . '/' . $scope . ', SignedHeaders=' . $signed . ', Signature=' . $signature];
        foreach ($headers as $k2 => $v) {
            if ($k2 !== 'host') {
                $list[] = $k2 . ': ' . $v;
            }
        }
        [$code, $body] = $this->Http('GET', 'https://' . self::IMAGE_HOST . $path, $list, null);
        if ($code === 403 || $code === 404) {
            return '';
        }
        if ($code !== 200) {
            throw new Exception('S3 HTTP ' . $code);
        }
        return $body;
    }

    // ---------------------------------------------------------------- login (Cognito SRP)

    private function Tokens(): array
    {
        $tokens = json_decode($this->ReadAttributeString('Tokens'), true) ?: [];
        if (($tokens['exp'] ?? 0) > time() + 300) {
            return $tokens;
        }
        if (!empty($tokens['refresh'])) {
            try {
                $result = $this->Aws('cognito-idp', 'AWSCognitoIdentityProviderService.InitiateAuth', ['AuthFlow' => 'REFRESH_TOKEN_AUTH', 'ClientId' => self::CLIENT_ID,
                    'AuthParameters'                                                                              => ['REFRESH_TOKEN' => $tokens['refresh']]]);
                return $this->StoreTokens($result['AuthenticationResult'] ?? [], (string) $tokens['refresh']);
            } catch (Throwable $e) {
                $this->SendDebug('Refresh', $e->getMessage(), 0);
            }
        }
        $blocked = $this->ReadAttributeInteger('AuthBlockedUntil');
        if ($blocked > time()) {
            throw new Exception(sprintf($this->Translate('Login paused until %s (wrong credentials?)'), date('H:i', $blocked)), self::STATUS_LOGIN_FAILED);
        }
        try {
            $result = $this->SrpLogin($this->ReadPropertyString('Username'), $this->ReadPropertyString('Password'));
        } catch (Throwable $e) {
            if (preg_match('/NotAuthorized|UserNotFound|UserNotConfirmed|PasswordResetRequired|challenge/i', $e->getMessage())) {
                $this->WriteAttributeInteger('AuthBlockedUntil', time() + 1800);
                throw new Exception($this->Translate('Login failed') . ': ' . $e->getMessage(), self::STATUS_LOGIN_FAILED);
            }
            throw $e;
        }
        $this->LogMessage($this->Translate('Login OK'), KL_MESSAGE);
        return $this->StoreTokens($result, '');
    }

    private function StoreTokens(array $result, string $refresh): array
    {
        if (empty($result['AccessToken']) || empty($result['IdToken'])) {
            throw new Exception('No tokens');
        }
        $tokens = ['access' => $result['AccessToken'], 'id' => $result['IdToken'], 'refresh' => $result['RefreshToken'] ?? $refresh,
            'exp'           => (int) ($this->Jwt($result['AccessToken'])['exp'] ?? time() + 3000), 'sub' => (string) ($this->Jwt($result['IdToken'])['sub'] ?? '')];
        $this->WriteAttributeString('Tokens', (string) json_encode($tokens));
        return $tokens;
    }

    private function Jwt(string $jwt): array
    {
        $parts = explode('.', $jwt);
        $data = json_decode((string) base64_decode(strtr($parts[1] ?? '', '-_', '+/')), true);
        return is_array($data) ? $data : [];
    }

    private function SrpLogin(string $user, string $password): array
    {
        if (!function_exists('gmp_powm')) {
            throw new Exception('PHP extension GMP missing');
        }
        $n = gmp_init(self::N_HEX, 16);
        $g = gmp_init(2);
        $k = gmp_init($this->HexHash('00' . self::N_HEX . '02'), 16);
        do {
            $a = gmp_mod(gmp_import(random_bytes(128)), $n);
            $bigA = gmp_powm($g, $a, $n);
        } while (gmp_cmp($bigA, 0) === 0);

        $first = $this->Aws('cognito-idp', 'AWSCognitoIdentityProviderService.InitiateAuth', ['AuthFlow' => 'USER_SRP_AUTH', 'ClientId' => self::CLIENT_ID,
            'AuthParameters'                                                                             => ['USERNAME' => $user, 'SRP_A' => gmp_strval($bigA, 16)]]);
        if (($first['ChallengeName'] ?? '') !== 'PASSWORD_VERIFIER') {
            throw new Exception('Unexpected challenge ' . ($first['ChallengeName'] ?? '-'));
        }
        $p = $first['ChallengeParameters'];
        $userId = (string) $p['USER_ID_FOR_SRP'];
        $bigB = gmp_init((string) $p['SRP_B'], 16);
        if (gmp_cmp(gmp_mod($bigB, $n), 0) === 0) {
            throw new Exception('Invalid SRP_B');
        }
        $u = gmp_init($this->HexHash($this->PadHex($bigA) . $this->PadHex($bigB)), 16);
        $pool = explode('_', self::USER_POOL)[1];
        $x = gmp_init($this->HexHash($this->PadHex((string) $p['SALT']) . hash('sha256', $pool . $userId . ':' . $password)), 16);
        $base = gmp_mod(gmp_sub($bigB, gmp_mul($k, gmp_powm($g, $x, $n))), $n);
        $s = gmp_powm($base, gmp_add($a, gmp_mul($u, $x)), $n);
        $prk = hash_hmac('sha256', (string) hex2bin($this->PadHex($s)), (string) hex2bin($this->PadHex($u)), true);
        $hkdf = substr(hash_hmac('sha256', "Caldera Derived Key\x01", $prk, true), 0, 16);
        $timestamp = gmdate('D M j H:i:s \U\T\C Y');
        $signature = base64_encode(hash_hmac('sha256', $pool . $userId . base64_decode((string) $p['SECRET_BLOCK']) . $timestamp, $hkdf, true));

        $second = $this->Aws('cognito-idp', 'AWSCognitoIdentityProviderService.RespondToAuthChallenge', ['ClientId' => self::CLIENT_ID, 'ChallengeName' => 'PASSWORD_VERIFIER',
            'ChallengeResponses'                                                                                    => ['TIMESTAMP' => $timestamp, 'USERNAME' => $userId,
                'PASSWORD_CLAIM_SECRET_BLOCK'                                                                                       => (string) $p['SECRET_BLOCK'], 'PASSWORD_CLAIM_SIGNATURE' => $signature]]);
        if (!isset($second['AuthenticationResult'])) {
            throw new Exception('Login not completed: challenge ' . ($second['ChallengeName'] ?? '?') . ' (MFA / new password are not supported)');
        }
        return $second['AuthenticationResult'];
    }

    private function HexHash(string $hex): string
    {
        return hash('sha256', (string) hex2bin($hex));
    }

    private function PadHex($value): string
    {
        $hex = is_string($value) ? $value : gmp_strval($value, 16);
        if (strlen($hex) % 2 === 1) {
            return '0' . $hex;
        }
        return strpos('89ABCDEFabcdef', $hex[0]) !== false ? '00' . $hex : $hex;
    }

    // ---------------------------------------------------------------- http

    private function Http(string $method, string $url, array $headers, ?string $body): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER  => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT                        => 8, CURLOPT_TIMEOUT => 20]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($response === false) {
            throw new Exception($this->Translate('Network error') . ': ' . $error);
        }
        $this->SendDebug($method . ' ' . strtok($url, '?'), $code . ' ' . substr((string) $response, 0, 300), 0);
        return [$code, (string) $response];
    }

    private function Aws(string $service, string $target, array $data): array
    {
        [$code, $text] = $this->Http(
            'POST',
            'https://' . $service . '.' . self::REGION . '.amazonaws.com/',
            ['Content-Type: application/x-amz-json-1.1', 'X-Amz-Target: ' . $target],
            (string) json_encode($data)
        );
        $json = json_decode($text, true);
        if ($code !== 200 || !is_array($json)) {
            $type = is_array($json) ? (string) ($json['__type'] ?? '') : '';
            throw new Exception(substr($target, strpos($target, '.') + 1) . ' HTTP ' . $code . ' ' . $type . ' ' . (is_array($json) ? (string) ($json['message'] ?? '') : substr($text, 0, 120)));
        }
        return $json;
    }

    private function GraphQL(array $tokens, string $query, array $variables): array
    {
        [$code, $text] = $this->Http(
            'POST',
            self::GRAPHQL,
            ['Content-Type: application/json', 'Authorization: ' . $tokens['access']],
            (string) json_encode(['query' => $query, 'variables' => $variables])
        );
        if ($code === 401) {
            $this->ExpireTokens();
        }
        $json = json_decode($text, true);
        if ($code !== 200 || !is_array($json)) {
            throw new Exception('GraphQL HTTP ' . $code . ' ' . substr($text, 0, 200));
        }
        if (!empty($json['errors'])) {
            throw new Exception('GraphQL: ' . substr((string) json_encode($json['errors'], JSON_UNESCAPED_UNICODE), 0, 300));
        }
        return $json['data'] ?? [];
    }

    private function Call(array $tokens, string $method, string $path, ?array $body = null)
    {
        $headers = ['auth-token: ' . $tokens['id']];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        [$code, $text] = $this->Http($method, self::REST . $path, $headers, $body === null ? null : (string) json_encode($body));
        if ($code === 401 || $code === 403) {
            $this->ExpireTokens();
        }
        if ($code < 200 || $code > 299) {
            throw new Exception('REST ' . $method . ' ' . strtok($path, '?') . ' HTTP ' . $code . ' ' . substr($text, 0, 200));
        }
        if (trim($text) === '') {
            return null;
        }
        return json_decode($text, true) ?? $text;
    }

    private function ExpireTokens(): void
    {
        $tokens = json_decode($this->ReadAttributeString('Tokens'), true) ?: [];
        if ($tokens !== []) {
            $tokens['exp'] = 0; // next call refreshes with the refresh token
            $this->WriteAttributeString('Tokens', (string) json_encode($tokens));
        }
    }

    // ---------------------------------------------------------------- helpers

    private function Events(): array
    {
        return json_decode($this->ReadAttributeString('Events'), true) ?: [];
    }

    private function ClassText(string $class): string
    {
        return $this->Translate(self::CLASSES[$class][0] ?? 'Undecidable');
    }

    private function Time($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            $number = (float) $value;
            return (int) ($number > 1e12 ? $number / 1000 : $number);
        }
        $time = strtotime((string) $value);
        return $time === false ? null : $time;
    }

    private function When(int $time): string
    {
        return date(date('Y-m-d', $time) === date('Y-m-d') ? 'H:i' : 'd.m. H:i', $time);
    }

    private function StaleAfter(): int
    {
        return max(300, 3 * max(30, $this->ReadPropertyInteger('UpdateInterval')));
    }

    private function SetValueIfChanged(string $ident, $value): void
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false || $id === 0) {
            return;
        }
        if ($this->GetValue($ident) !== $value || IPS_GetVariable($id)['VariableUpdated'] === 0) {
            $this->SetValue($ident, $value);
        }
    }

    private function RegisterProfiles(): void
    {
        $this->Associations('ZMOUSE.Online', VARIABLETYPE_BOOLEAN, 'Network', [0 => ['Offline', 0xe74c3c], 1 => ['Online', 0x2ecc71]]);
        $undecidable = [];
        foreach (self::UNDECIDABLE_MODES as $value => $text) {
            $undecidable[$value] = [$text, [0x5ec8e5, 0x2ecc71, 0xe74c3c][$value]];
        }
        $this->Associations('ZMOUSE.Undecidable', VARIABLETYPE_INTEGER, 'Information', $undecidable);
        $times = [];
        foreach (self::PREY_BLOCK_TIMES as $seconds) {
            $times[$seconds] = [$seconds < 60 ? $seconds . ' s' : ($seconds < 3600 ? ($seconds / 60) . ' min' : '1 h'), -1];
        }
        $this->Associations('ZMOUSE.BlockTime', VARIABLETYPE_INTEGER, 'Clock', $times, false);
        $this->Associations('ZMOUSE.Entry', VARIABLETYPE_INTEGER, 'Lock', [0 => ['Free entry', 0x2ecc71], 1 => ['Block prey', 0x5ec8e5], 2 => ['Face detection', 0x9b59b6], 3 => ['Locked', 0xe74c3c]]);
        $this->Associations('ZMOUSE.Exit', VARIABLETYPE_INTEGER, 'Lock', [0 => ['Open', 0x2ecc71], 1 => ['Locked', 0xe74c3c], 2 => ['Time based', 0x5ec8e5]]);
        if (!IPS_VariableProfileExists('ZMOUSE.Count')) {
            IPS_CreateVariableProfile('ZMOUSE.Count', VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileIcon('ZMOUSE.Count', 'Repeat');
        IPS_SetVariableProfileText('ZMOUSE.Count', '', '×');
    }

    private function Associations(string $name, int $type, string $icon, array $values, bool $translate = true): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileIcon($name, $icon);
        foreach ($values as $value => [$text, $color]) {
            IPS_SetVariableProfileAssociation($name, $value, $translate ? $this->Translate($text) : $text, '', $color);
        }
    }

    // ---------------------------------------------------------------- tile

    private function UpdateTile(): void
    {
        // images only when they changed (they stay in the tile)
        $version = (string) $this->ReadAttributeInteger('ImageVersion');
        $withImages = $this->GetBuffer('ImagesSent') !== $version;
        $this->SetBuffer('ImagesSent', $version);
        $this->UpdateVisualizationValue((string) json_encode($this->TileData($withImages), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function ImageData(string $ident): string
    {
        $media = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($media === false) {
            return '';
        }
        $content = IPS_GetMediaContent($media);
        return $content === '' ? '' : 'data:image/jpeg;base64,' . $content;
    }

    private function TileData(bool $withImages = false): array
    {
        $device = json_decode($this->ReadAttributeString('Device'), true) ?: [];
        $events = [];
        $series = $this->SeriesList();
        $prey = false;
        foreach ($this->Events() as $i => $e) {
            // the list of the tile, plus the last prey if it is older
            $first = $e['g'] === 'prey' && !$prey;
            $prey = $prey || $first;
            if ($i < 12 || $first) {
                $events[] = ['id' => $e['id'], 't' => $e['t'], 'g' => $e['g'], 'text' => $this->ClassText($e['c']), 'cat' => $e['cat'], 's' => count($series[$e['id']]['f'] ?? [])];
            }
        }
        $done = json_decode($this->ReadAttributeString('ImageEvents'), true) ?: [];
        $get = fn (string $ident) => @$this->GetIDForIdent($ident) ? $this->GetValue($ident) : null;
        $translations = [];
        foreach (['Online', 'Offline', 'since', 'Prey block', 'On', 'Off', 'When undecidable', 'Lock time after prey', 'Announce prey', 'Today', 'Entries', 'Exits',
            'Prey', 'This month', 'Last prey', 'Last event', 'Recent events', 'No data yet', 'Updated', 'Data outdated', 'Entry', 'Exit', 'Settings', 'No prey today',
            'Smart', 'Always open', 'Always block', 'Free entry', 'Block prey', 'Face detection', 'Locked', 'Open', 'Time based', 'unknown cat',
            'Protection active', 'Prey block off', 'Entries today', 'Exits today', 'Prey today', 'Prey this month', 'ago', 'Flap locks after prey', 'Prey is only detected', 'Prey message', 'Orange message in the message list',
            'Push on prey', 'Tap opens this tile with the photo', 'Statistics', 'Prey per month', 'Prey by time of day', 'Prey per cat', 'logged since', 'no prey logged yet',
            'SureFlap only out until', 'Night mode', 'no announcements', 'Play', 'Pause'] as $text) {
            $translations[$text] = $this->Translate($text);
        }
        $display = trim($this->ReadPropertyString('DisplayName'));
        return ['device'  => $display !== '' ? $display : ($device['name'] ?? ''), 'online' => $get('Online'), 'onlineSince' => $get('OnlineSince'),
            'preyBlock'   => $get('PreyBlock'), 'undecidable' => $get('Undecidable'), 'blockTime' => $get('PreyBlockTime'), 'blockTimes' => self::PREY_BLOCK_TIMES,
            'announce'    => $get('AnnouncePrey'), 'message' => $get('MessagePrey'), 'push' => $get('PushPrey'),
            'stats'       => $this->PreyStatistics(), 'flapUntil' => (int) ((json_decode($this->ReadAttributeString('FlapRestore'), true) ?: [])['until'] ?? 0),
            'night'       => $this->ReadPropertyBoolean('NightMode') ? [$this->ReadPropertyString('NightFrom'), $this->ReadPropertyString('NightTo'), $this->IsNight()] : null, 'entry' => $get('EntryMode'), 'exit' => $get('ExitMode'),
            'today'       => ['in' => $get('InToday'), 'out' => $get('OutToday'), 'prey' => $get('PreyToday')], 'month' => $get('PreyMonth'),
            'events'      => $events, 'eventImage' => $done['EventImage'] ?? '', 'preyImage' => $done['PreyImage'] ?? '',
            'images'      => $withImages ? ['event' => $this->ImageData('EventImage'), 'prey' => $this->ImageData('PreyImage'), 'history' => $this->HistoryData()] : null,
            'last'        => $this->ReadAttributeInteger('LastUpdate'), 'stale' => $this->StaleAfter(), 'now' => time(),
            'error'       => $this->GetStatus() === IS_ACTIVE ? '' : $this->ReadAttributeString('LastError'),
            'theme'       => $this->ReadPropertyInteger('TileTheme'), 't' => $translations];
    }
}
