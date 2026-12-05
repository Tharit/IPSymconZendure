<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/ModuleUtilities.php';

/**
 * Zendure SolarFlow (2400 AC+ and relatives) on the Symcon MQTT Server.
 *
 * The device talks to its own broker (cloud protocol, redirected by DNS); that broker bridges
 *   device -> Symcon  /<pk>/<id>/...     as <BaseTopic>/data/<pk>/<id>/...
 *   Symcon -> device  <BaseTopic>/cmd/<pk>/<id>/...  as iot/<pk>/<id>/...
 *
 * Property names, units and write formats follow the official zenSDK property doc
 * (github.com/Zendure/zenSDK, docs/en_properties.md) and Zendure-HA 2.0.0-pre3
 * (custom_components/zendure_ha/zendure/solarflow.py, battery.py, device.py).
 */
class ZendureSolarFlow extends IPSModule
{
    use ModuleUtilities;

    private const MQTT_SERVER = '{C6D2AEB3-6E1F-4B2E-8E69-3A1A00246850}';
    private const MQTT_TX = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';

    // Converters for reported values
    private const RAW = 0;        // as reported
    private const BOOL = 1;       // 0/1 -> bool
    private const DECIKELVIN = 2; // 0.1 K -> °C (device.py temp_convert)
    private const CENTI = 3;      // signed 16 bit, 0.01 -> unit (device.py centi_convert)
    private const DECI = 4;       // signed 16 bit, 0.1 -> unit (device.py deci_convert)
    private const PERMILLE = 5;   // 0.1 % -> % (minSoc/socSet, solarflow.py factor=0.1)

    /**
     * Reported device properties -> variables.
     * ident => [property, variable type, profile, position, converter, created on first report only]
     */
    private const VALUES = [
        'SoC'              => ['electricLevel',   VARIABLETYPE_INTEGER, '~Battery.100',          10, self::RAW,        false],
        'PackState'        => ['packState',       VARIABLETYPE_INTEGER, 'Zendure.PackState',     11, self::RAW,        false],
        'HomeOutput'       => ['outputHomePower', VARIABLETYPE_INTEGER, 'Zendure.Power',         20, self::RAW,        false],
        'GridInput'        => ['gridInputPower',  VARIABLETYPE_INTEGER, 'Zendure.Power',         21, self::RAW,        false],
        'BatteryCharge'    => ['outputPackPower', VARIABLETYPE_INTEGER, 'Zendure.Power',         23, self::RAW,        false],
        'BatteryDischarge' => ['packInputPower',  VARIABLETYPE_INTEGER, 'Zendure.Power',         24, self::RAW,        false],
        'SolarPower'       => ['solarInputPower', VARIABLETYPE_INTEGER, 'Zendure.Power',         25, self::RAW,        true],
        'SolarPower1'      => ['solarPower1',     VARIABLETYPE_INTEGER, 'Zendure.Power',         26, self::RAW,        true],
        'SolarPower2'      => ['solarPower2',     VARIABLETYPE_INTEGER, 'Zendure.Power',         27, self::RAW,        true],
        'SolarPower3'      => ['solarPower3',     VARIABLETYPE_INTEGER, 'Zendure.Power',         28, self::RAW,        true],
        'SolarPower4'      => ['solarPower4',     VARIABLETYPE_INTEGER, 'Zendure.Power',         29, self::RAW,        true],
        'OffGridPower'     => ['gridOffPower',    VARIABLETYPE_INTEGER, 'Zendure.Power',         30, self::RAW,        true],
        'Temperature'      => ['hyperTmp',        VARIABLETYPE_FLOAT,   '~Temperature',          40, self::DECIKELVIN, false],
        'GridState'        => ['gridState',       VARIABLETYPE_BOOLEAN, 'Zendure.Grid',          41, self::BOOL,       false],
        'Bypass'           => ['pass',            VARIABLETYPE_BOOLEAN, '~Switch',               42, self::BOOL,       false],
        'Heating'          => ['heatState',       VARIABLETYPE_BOOLEAN, '~Switch',               43, self::BOOL,       false],
        'ReverseFlow'      => ['reverseState',    VARIABLETYPE_BOOLEAN, '~Switch',               44, self::BOOL,       true],
        'SocLimit'         => ['socLimit',        VARIABLETYPE_INTEGER, 'Zendure.SocLimit',      45, self::RAW,        false],
        'SocStatus'        => ['socStatus',       VARIABLETYPE_INTEGER, 'Zendure.SocStatus',     48, self::RAW,        true],
        'BatteryVoltage'   => ['BatVolt',         VARIABLETYPE_FLOAT,   '~Volt',                 46, self::CENTI,      true],
        'RSSI'             => ['rssi',            VARIABLETYPE_INTEGER, 'Zendure.RSSI',          47, self::RAW,        true],
        'AcMode'           => ['acMode',          VARIABLETYPE_INTEGER, 'Zendure.AcMode',        50, self::RAW,        false],
        'OutputLimit'      => ['outputLimit',     VARIABLETYPE_INTEGER, 'Zendure.Power',         51, self::RAW,        false],
        'InputLimit'       => ['inputLimit',      VARIABLETYPE_INTEGER, 'Zendure.Power',         52, self::RAW,        false],
        'MaxOutputPower'   => ['inverseMaxPower', VARIABLETYPE_INTEGER, 'Zendure.Power',         53, self::RAW,        false],
        'MaxChargePower'   => ['chargeMaxLimit',  VARIABLETYPE_INTEGER, 'Zendure.Power',         54, self::RAW,        false],
        // controls: also reported, written in RequestAction
        'MinSoc'           => ['minSoc',          VARIABLETYPE_FLOAT,   'Zendure.MinSoc',        61, self::PERMILLE,   false],
        'MaxSoc'           => ['socSet',          VARIABLETYPE_FLOAT,   'Zendure.MaxSoc',        62, self::PERMILLE,   false],
        'GridOffMode'      => ['gridOffMode',     VARIABLETYPE_INTEGER, 'Zendure.GridOffMode',   63, self::RAW,        false],
        'GridReverse'      => ['gridReverse',     VARIABLETYPE_INTEGER, 'Zendure.GridReverse',   64, self::RAW,        false],
        'SmartMode'        => ['smartMode',       VARIABLETYPE_BOOLEAN, '~Switch',               65, self::BOOL,       false],
        'AutoHeat'         => ['autoHeat',        VARIABLETYPE_BOOLEAN, '~Switch',               66, self::BOOL,       true],
        'Lamp'             => ['lampSwitch',      VARIABLETYPE_BOOLEAN, '~Switch',               67, self::BOOL,       true],
    ];

    /** Display names (English; German in locale.json). */
    private const NAMES = [
        'SoC' => 'State of charge', 'PackState' => 'Battery state', 'HomeOutput' => 'Output to home',
        'GridInput' => 'Input from grid', 'BatteryCharge' => 'Battery charge power', 'BatteryDischarge' => 'Battery discharge power',
        'SolarPower' => 'Solar power', 'SolarPower1' => 'PV1 power', 'SolarPower2' => 'PV2 power', 'SolarPower3' => 'PV3 power',
        'SolarPower4' => 'PV4 power', 'OffGridPower' => 'Off-grid socket power', 'Temperature' => 'Device temperature',
        'GridState' => 'Grid', 'Bypass' => 'Bypass', 'Heating' => 'Battery heating', 'ReverseFlow' => 'Reverse flow',
        'SocLimit' => 'SoC limit state', 'SocStatus' => 'SoC calibration', 'BatteryVoltage' => 'Battery voltage', 'RSSI' => 'Wi-Fi signal',
        'AcMode' => 'AC mode', 'OutputLimit' => 'Output limit', 'InputLimit' => 'Input limit',
        'MaxOutputPower' => 'Maximum output power', 'MaxChargePower' => 'Maximum charge power',
        'MinSoc' => 'Minimum SoC', 'MaxSoc' => 'Maximum SoC', 'GridOffMode' => 'Off-grid socket mode',
        'GridReverse' => 'Energy export', 'SmartMode' => 'Smart mode', 'AutoHeat' => 'Automatic battery heating', 'Lamp' => 'LED',
    ];

    /** Variables the user may change, and the property each writes. */
    private const ACTIONS = ['Setpoint', 'MinSoc', 'MaxSoc', 'GridOffMode', 'GridReverse', 'SmartMode', 'AutoHeat', 'Lamp'];

    public function Create()
    {
        //Never delete this line!
        parent::Create();

        $this->ConnectParent(self::MQTT_SERVER);

        $this->RegisterPropertyString('BaseTopic', 'zendure');
        $this->RegisterPropertyString('ProductKey', '');
        $this->RegisterPropertyString('DeviceId', '');
        $this->RegisterPropertyInteger('OfflineTimeout', 300);
        $this->RegisterPropertyInteger('MaxPower', 2400);

        $this->RegisterAttributeInteger('MessageId', 0);
        $this->RegisterAttributeString('Firmware', '');

        $this->RegisterTimer('OnlineCheck', 60 * 1000, 'ZSF_CheckOnline($_IPS[\'TARGET\']);');
        $this->RegisterTimer('FetchHems', 0, 'ZSF_FetchHems($_IPS[\'TARGET\']);');

        $this->RegisterProfiles();

        $this->RegisterVariableBoolean('Online', $this->Translate('Online'), 'Zendure.Online', 1);
        $this->RegisterVariableInteger('LastUpdate', $this->Translate('Last update'), '~UnixTimestamp', 2);
        $this->RegisterVariableInteger('NetPower', $this->Translate('Net power to home'), 'Zendure.Power', 22);
        $this->RegisterVariableInteger('Setpoint', $this->Translate('Power setpoint'), 'Zendure.Setpoint', 60);
        $this->RegisterVariableFloat('EnergyCharged', $this->Translate('Energy charged'), '~Electricity', 31);
        $this->RegisterVariableFloat('EnergyDischarged', $this->Translate('Energy discharged'), '~Electricity', 32);
        $this->EnableAction('Setpoint');

        foreach (self::VALUES as $ident => $def) {
            if (!$def[5]) {
                $this->MaintainValue($ident);
            }
        }
    }

    public function ApplyChanges()
    {
        //Never delete this line!
        parent::ApplyChanges();

        $this->RegisterProfiles();

        $id = $this->ReadPropertyString('DeviceId');
        if ($this->ReadPropertyString('ProductKey') === '' || $id === '') {
            $this->SetReceiveDataFilter('.*NOTHING-CONFIGURED.*');
            $this->SetStatus(104);
            return;
        }
        // the device id is unique enough for the coarse filter; the exact topic is checked in ReceiveData
        $this->SetReceiveDataFilter('.*' . preg_quote($id, '/') . '.*');
        $this->SetStatus(102);

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->Refresh();
        }
    }

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data) || !isset($data['Topic'])) {
            return '';
        }
        $prefix = $this->DataTopic();
        if (strpos($data['Topic'], $prefix) !== 0) {
            return '';
        }
        $sub = substr($data['Topic'], strlen($prefix));
        $raw = $this->DecodePayload((string) ($data['Payload'] ?? ''));
        $this->SendDebug($sub, $raw, 0);
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return '';
        }

        switch ($sub) {
            case 'properties/report':
                $this->HandleReport($payload);
                break;
            case 'properties/energy':
                // the fast report of a device with a hemsId, under other names (solarflow.py update_properties caller)
                $p = $payload['properties'] ?? [];
                $map = [];
                if (isset($p['chargePower'])) {
                    $map['gridInputPower'] = $p['chargePower'];
                }
                if (isset($p['outputPower'])) {
                    $map['outputHomePower'] = $p['outputPower'];
                }
                if ($map) {
                    $this->HandleReport(['properties' => $map]);
                }
                break;
            case 'firmware/report':
                $this->WriteAttributeString('Firmware', $raw);
                break;
        }
        return '';
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Setpoint':
                $this->SetPower((int) $Value);
                return;
            case 'MinSoc':
            case 'MaxSoc':
                $value = $Ident === 'MinSoc' ? max(0, min(50, (float) $Value)) : max(70, min(100, (float) $Value));
                $value = round($value);
                $sent = $this->WriteProperties([self::VALUES[$Ident][0] => (int) ($value * 10)]);
                if ($sent) {
                    $this->SetTimerInterval('FetchHems', 2000);
                }
                break;
            case 'GridOffMode':
            case 'GridReverse':
                $value = (int) $Value;
                if ($value < 0 || $value > 2) {
                    throw new Exception('Invalid value');
                }
                $sent = $this->WriteProperties([self::VALUES[$Ident][0] => $value]);
                break;
            case 'SmartMode':
            case 'AutoHeat':
            case 'Lamp':
                $value = (bool) $Value;
                $sent = $this->WriteProperties([self::VALUES[$Ident][0] => $value ? 1 : 0]);
                break;
            default:
                throw new Exception('Invalid Ident');
        }
        // Symcon convention: the variable takes the requested value once the command is out, so a caller
        // (e.g. an energy manager) sees its request accepted; the next report overwrites it with what the device took
        if ($sent) {
            $this->SetValueIfChanged($Ident, $value);
        }
    }

    /**
     * Power setpoint in W: > 0 discharges to the home, < 0 charges from the grid, 0 stops.
     * Same limits as Zendure-HA's _limits() (solarflow.py:45-51): acMode 1 charges, 2 discharges.
     */
    public function SetPower(int $Watts): bool
    {
        $max = $this->ReadPropertyInteger('MaxPower');
        $out = $this->GetValueOr('MaxOutputPower', $max) ?: $max;
        $in = $this->GetValueOr('MaxChargePower', $max) ?: $max;
        $Watts = max(-$in, min($out, $Watts));
        if ($Watts > 0) {
            $props = ['acMode' => 2, 'outputLimit' => $Watts, 'inputLimit' => 0];
        } elseif ($Watts < 0) {
            $props = ['acMode' => 1, 'outputLimit' => 0, 'inputLimit' => -$Watts];
        } else {
            $props = ['acMode' => 2, 'outputLimit' => 0, 'inputLimit' => 0];
        }
        if (!$this->WriteProperties($props)) {
            return false;
        }
        // as RequestAction: show the (clamped) setpoint at once; the next report with the limits confirms or corrects it
        $this->SetValueIfChanged('Setpoint', $Watts);
        return true;
    }

    /** Ask the device for a full report. */
    public function Refresh()
    {
        $this->Publish('properties/read', ['properties' => ['getAll']], false);
    }

    /** Write raw device properties, e.g. ZSF_WriteRaw($id, '{"lampSwitch": 1}'). */
    public function WriteRaw(string $Properties)
    {
        $props = json_decode($Properties, true);
        if (!is_array($props)) {
            throw new Exception('Properties must be a JSON object');
        }
        $this->WriteProperties($props);
    }

    /** The last firmware/report the device sent, as JSON. */
    public function GetFirmware(): string
    {
        return $this->ReadAttributeString('Firmware');
    }

    public function CheckOnline()
    {
        $last = $this->GetValue('LastUpdate');
        $online = $last > 0 && time() - $last <= $this->ReadPropertyInteger('OfflineTimeout');
        if ($this->GetValue('Online') !== $online) {
            $this->SetValue('Online', $online);
        }
    }

    /** HEMS keeps its own copy of the SoC limits and refetches them on request (solarflow.py:209-211). */
    public function FetchHems()
    {
        $this->SetTimerInterval('FetchHems', 0);
        $this->Publish('function/invoke', ['function' => 'fetchHems', 'arguments' => (object) []]);
    }

    // ---------------------------------------------------------------- internals

    private function HandleReport(array $payload)
    {
        $props = $payload['properties'] ?? [];
        if (!is_array($props)) {
            $props = [];
        }
        // before the new values: the power of the previous report held until now
        $this->IntegrateEnergy();
        foreach (self::VALUES as $ident => $def) {
            if (!array_key_exists($def[0], $props)) {
                continue;
            }
            $this->MaintainValue($ident);
            $this->SetValueIfChanged($ident, $this->Convert($props[$def[0]], $def[4], $def[1]));
        }

        // derived values; reports may be partial, so they are built from the variables
        if (array_key_exists('outputHomePower', $props) || array_key_exists('gridInputPower', $props)) {
            $this->SetValueIfChanged('NetPower', $this->GetValueOr('HomeOutput', 0) - $this->GetValueOr('GridInput', 0));
        }
        if (array_key_exists('acMode', $props) || array_key_exists('outputLimit', $props) || array_key_exists('inputLimit', $props)) {
            $mode = $this->GetValueOr('AcMode', 2);
            $this->SetValueIfChanged('Setpoint', $mode === 1 ? -$this->GetValueOr('InputLimit', 0) : $this->GetValueOr('OutputLimit', 0));
        }

        if (isset($payload['packData']) && is_array($payload['packData'])) {
            foreach ($payload['packData'] as $pack) {
                if (is_array($pack) && isset($pack['sn'])) {
                    $this->HandlePack($pack);
                }
            }
        }

        if ($props || isset($payload['packData'])) {
            $this->SetValue('LastUpdate', time());
            if (!$this->GetValue('Online')) {
                $this->SetValue('Online', true);
            }
        }
    }

    /**
     * kWh counters at the AC side, from GridInput (charged) and HomeOutput (discharged), as Zendure-HA's
     * integrator (sensor.py _aggregate): the power of the last report counts until the next report.
     * The device reports every few seconds, also at 0 W, so no timer. After a gap longer than OfflineTimeout
     * the power in between is unknown: nothing is counted, the integration starts again from now.
     */
    private function IntegrateEnergy()
    {
        if (!IPS_SemaphoreEnter('ZSF_Energy_' . $this->InstanceID, 2000)) {
            return;
        }
        $now = microtime(true);
        $last = (float) $this->GetBuffer('EnergyTime');
        $this->SetBuffer('EnergyTime', (string) $now);
        $dt = $now - $last;
        if ($last > 0 && $dt > 0 && $dt <= $this->ReadPropertyInteger('OfflineTimeout')) {
            $this->AddEnergy('EnergyCharged', $this->GetValueOr('GridInput', 0), $dt);
            $this->AddEnergy('EnergyDischarged', $this->GetValueOr('HomeOutput', 0), $dt);
        }
        IPS_SemaphoreLeave('ZSF_Energy_' . $this->InstanceID);
    }

    private function AddEnergy(string $ident, int $watts, float $seconds)
    {
        if ($watts <= 0) {
            return;
        }
        $this->SetValue($ident, $this->GetValue($ident) + $watts * $seconds / 3600000.0);
    }

    /** One battery pack (packData entry): a few variables per pack, created on first sight. */
    private function HandlePack(array $pack)
    {
        $sn = (string) $pack['sn'];
        $tag = preg_replace('/[^A-Za-z0-9]/', '', substr($sn, -6));
        $index = $this->PackIndex($sn);
        $base = 100 + $index * 10;
        $name = sprintf($this->Translate('Pack %s'), $sn);

        $vars = [
            'socLevel' => ['SoC',         VARIABLETYPE_INTEGER, '~Battery.100',      self::RAW],
            'state'    => ['State',       VARIABLETYPE_INTEGER, 'Zendure.PackState', self::RAW],
            'power'    => ['Power',       VARIABLETYPE_INTEGER, 'Zendure.Power',     self::RAW],
            'maxTemp'  => ['Temperature', VARIABLETYPE_FLOAT,   '~Temperature',      self::DECIKELVIN],
            'totalVol' => ['Voltage',     VARIABLETYPE_FLOAT,   '~Volt',             self::CENTI],
            'batcur'   => ['Current',     VARIABLETYPE_FLOAT,   '~Ampere',           self::DECI],
        ];
        $pos = 0;
        foreach ($vars as $key => [$suffix, $type, $profile, $conv]) {
            $pos++;
            if (!array_key_exists($key, $pack)) {
                continue;
            }
            $ident = 'Pack' . $tag . $suffix;
            $this->MaintainVariable($ident, $name . ' ' . $this->Translate($suffix), $type, $profile, $base + $pos, true);
            $this->SetValueIfChanged($ident, $this->Convert($pack[$key], $conv, $type));
        }
    }

    private function PackIndex(string $sn): int
    {
        $packs = $this->GetBuffer('Packs') === '' ? [] : $this->MUGetBuffer('Packs');
        if (!in_array($sn, $packs, true)) {
            $packs[] = $sn;
            $this->MUSetBuffer('Packs', $packs);
        }
        return (int) array_search($sn, $packs, true);
    }

    private function MaintainValue(string $ident)
    {
        $def = self::VALUES[$ident];
        if (@$this->GetIDForIdent($ident) !== false) {
            return;
        }
        $this->MaintainVariable($ident, $this->Translate(self::NAMES[$ident]), $def[1], $def[2], $def[3], true);
        if (in_array($ident, self::ACTIONS, true)) {
            $this->EnableAction($ident);
        }
    }

    private function Convert($value, int $conv, int $type)
    {
        switch ($conv) {
            case self::BOOL:
                return (bool) $value;
            case self::DECIKELVIN:
                return round(((float) $value - 2731) / 10, 1);
            case self::CENTI:
                return $this->Signed16((int) $value) / 100.0;
            case self::DECI:
                return $this->Signed16((int) $value) / 10.0;
            case self::PERMILLE:
                return (float) $value / 10.0;
        }
        switch ($type) {
            case VARIABLETYPE_INTEGER:
                return (int) $value;
            case VARIABLETYPE_FLOAT:
                return (float) $value;
            case VARIABLETYPE_BOOLEAN:
                return (bool) $value;
        }
        return (string) $value;
    }

    private function Signed16(int $v): int
    {
        return $v >= 32768 ? $v - 65536 : $v;
    }

    private function WriteProperties(array $properties): bool
    {
        return $this->Publish('properties/write', ['properties' => $properties]);
    }

    /** Publish to the device: messageId, timestamp and deviceId as Zendure-HA adds them (solarflow.py:188-198). */
    private function Publish(string $sub, array $command, bool $envelope = true): bool
    {
        if ($this->GetStatus() !== 102 || !$this->HasActiveParent()) {
            $this->SendDebug('Publish', 'not configured or no active MQTT server, dropped: ' . $sub, 0);
            return false;
        }
        if ($envelope) {
            $id = $this->ReadAttributeInteger('MessageId') + 1;
            $this->WriteAttributeInteger('MessageId', $id % 1000000);
            $command['messageId'] = $id;
            $command['timestamp'] = time();
            $command['deviceId'] = $this->ReadPropertyString('DeviceId');
        }
        $topic = $this->CmdTopic() . $sub;
        $payload = json_encode($command, JSON_UNESCAPED_SLASHES);
        $this->SendDebug('-> ' . $sub, $payload, 0);
        $this->SendDataToParent(json_encode([
            'DataID'           => self::MQTT_TX,
            'PacketType'       => 3,
            'QualityOfService' => 0,
            'Retain'           => false,
            'Topic'            => $topic,
            'Payload'          => $payload,
        ], JSON_UNESCAPED_SLASHES));
        return true;
    }

    private function DataTopic(): string
    {
        return $this->TopicFor('data');
    }

    private function CmdTopic(): string
    {
        return $this->TopicFor('cmd');
    }

    private function TopicFor(string $kind): string
    {
        $base = trim($this->ReadPropertyString('BaseTopic'), '/');
        return ($base === '' ? '' : $base . '/') . $kind . '/' . $this->ReadPropertyString('ProductKey') . '/' . $this->ReadPropertyString('DeviceId') . '/';
    }

    /** Plain JSON as the reference module receives it; a hex-encoded payload (some Symcon versions) is decoded too. */
    private function DecodePayload(string $payload): string
    {
        $trim = ltrim($payload);
        if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
            return $payload;
        }
        if ($payload !== '' && strlen($payload) % 2 === 0 && ctype_xdigit($payload)) {
            $bin = hex2bin($payload);
            if ($bin !== false) {
                return $bin;
            }
        }
        return $payload;
    }

    private function GetValueOr(string $ident, $default)
    {
        return @$this->GetIDForIdent($ident) !== false ? $this->GetValue($ident) : $default;
    }

    private function SetValueIfChanged(string $ident, $value)
    {
        if (@$this->GetIDForIdent($ident) === false) {
            return;
        }
        if ($this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function RegisterProfiles()
    {
        $max = $this->ReadPropertyInteger('MaxPower');

        $this->RegisterProfileInteger('Zendure.Power', 'Electricity', '', ' W', 0, 0, 0);
        $this->RegisterProfileInteger('Zendure.Setpoint', 'Electricity', '', ' W', -$max, $max, 50);
        $this->RegisterProfileInteger('Zendure.RSSI', 'Intensity', '', ' dBm', -100, 0, 0);
        $this->RegisterProfileFloat('Zendure.MinSoc', 'Battery', '', ' %', 0, 50, 1, 0);
        $this->RegisterProfileFloat('Zendure.MaxSoc', 'Battery', '', ' %', 70, 100, 1, 0);

        $this->RegisterProfileBooleanEx('Zendure.Online', 'Network', '', '', [
            [false, $this->Translate('Offline'), '', 0xFF0000],
            [true,  $this->Translate('Online'),  '', 0x00FF00],
        ]);
        $this->RegisterProfileBooleanEx('Zendure.Grid', 'Plug', '', '', [
            [false, $this->Translate('No grid'),   '', 0xFF0000],
            [true,  $this->Translate('Connected'), '', -1],
        ]);
        // zenSDK packData.state: 0 standby, 1 charging, 2 discharging; packState uses the same range (0-2)
        $this->RegisterProfileIntegerEx('Zendure.PackState', 'Battery', '', '', [
            [0, $this->Translate('Standby'),     '', -1],
            [1, $this->Translate('Charging'),    '', 0x00FF00],
            [2, $this->Translate('Discharging'), '', 0xFFA500],
        ]);
        // zenSDK: socLimit 0-2. Meaning of 1/2 is an inference (max reached / min reached), check against the app
        $this->RegisterProfileIntegerEx('Zendure.SocLimit', 'Battery', '', '', [
            [0, $this->Translate('Normal'),          '', -1],
            [1, $this->Translate('Max SoC reached'), '', -1],
            [2, $this->Translate('Min SoC reached'), '', -1],
        ]);
        // socStatus: 0 operation, 1 auto-calibration (Zendure-HA before 2.0, translations/en.json soc_status)
        $this->RegisterProfileIntegerEx('Zendure.SocStatus', 'Battery', '', '', [
            [0, $this->Translate('Operation'),   '', -1],
            [1, $this->Translate('Calibrating'), '', 0xFFA500],
        ]);
        $this->RegisterProfileIntegerEx('Zendure.AcMode', 'Information', '', '', [
            [1, $this->Translate('Charge'),    '', -1],
            [2, $this->Translate('Discharge'), '', -1],
        ]);
        $this->RegisterProfileIntegerEx('Zendure.GridOffMode', 'Plug', '', '', [
            [0, $this->Translate('Normal'),  '', -1],
            [1, $this->Translate('Economic'), '', -1],
            [2, $this->Translate('Off'),     '', -1],
        ]);
        $this->RegisterProfileIntegerEx('Zendure.GridReverse', 'Plug', '', '', [
            [0, $this->Translate('Disabled'),  '', -1],
            [1, $this->Translate('Allowed'),   '', -1],
            [2, $this->Translate('Forbidden'), '', -1],
        ]);
    }
}
