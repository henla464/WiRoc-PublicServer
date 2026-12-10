<?php

/**
 * Monitoring and device-command tools exposed over MCP. Every method returns compact plain text.
 * All user-supplied strings are bound parameters; integers are clamped before SQL interpolation.
 * Command-queue tools reuse the same requireDeviceAccess scoping as the read tools.
 */
class McpMonitorTools
{
    private $helperFactory;
    private $helper;
    /** null = the shared admin key (sees everything); ['userId'=>int,'isAdmin'=>bool] = a user's token */
    private $principal;

    public function __construct(callable $helperFactory, $principal = null) {
        $this->helperFactory = $helperFactory;
        $this->principal = $principal;
    }

    private function isUnrestricted() {
        return $this->principal === null || !empty($this->principal['isAdmin']);
    }

    private function visibleToUserId() {
        return $this->isUnrestricted() ? null : (int)$this->principal['userId'];
    }

    private function requireCompetitionAccess($competitionId) {
        if ($this->isUnrestricted()) return;
        if (!$this->helper()->UserHasCompetitionAccess($this->principal['userId'], false, $competitionId)) {
            throw new InvalidArgumentException("You do not have access to competition $competitionId");
        }
    }

    private function requireDeviceAccess($btAddress) {
        if ($this->isUnrestricted()) return;
        if (!$this->helper()->UserCanMonitorDevice($this->principal['userId'], $btAddress)) {
            throw new InvalidArgumentException("You do not have access to device $btAddress");
        }
    }

    private function requireCompetitionEditAccess($competitionId) {
        if ($this->isUnrestricted()) return;
        if (!$this->helper()->UserHasCompetitionAccess($this->principal['userId'], false, $competitionId, true)) {
            throw new InvalidArgumentException("You do not have edit access to competition $competitionId");
        }
    }

    /**
     * Deliberately NOT gated by isUnrestricted()/isAdmin: assigning a device to a competition requires an
     * explicit DeviceAccesses grant for that exact device, on this exact account - full stop. Admin status
     * and competition access don't qualify, by design (an admin can't assign a device they weren't granted).
     */
    private function requireExplicitDeviceGrant($btAddress) {
        if ($this->principal === null) {
            throw new InvalidArgumentException('A specific account is required for this action');
        }
        if (!$this->helper()->UserHasExplicitDeviceGrant((int)$this->principal['userId'], $btAddress)) {
            throw new InvalidArgumentException("You do not have an explicit DeviceAccesses grant for $btAddress - competition access or admin status does not count for this action");
        }
    }

    private function helper() {
        if ($this->helper === null) {
            $factory = $this->helperFactory;
            $this->helper = $factory();
        }
        return $this->helper;
    }

    public static function definitions() {
        return [
            [
                'name' => 'list_competitions',
                'description' => 'List competitions on the WiRoc monitoring server (id, name, created time).',
                'inputSchema' => ['type' => 'object', 'properties' => (object)[], 'additionalProperties' => false],
            ],
            [
                'name' => 'list_devices',
                'description' => 'One line per WiRoc device: BT address, name, control, battery, report/internet freshness, low-battery flag, public/LAN IP, versions. Use only_issues=true to see only devices that need attention.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'competition_id' => ['type' => 'integer', 'description' => 'Only devices assigned to this competition'],
                        'only_issues' => ['type' => 'boolean', 'description' => 'Only devices not reporting, without internet, low battery or battery below 20%', 'default' => false],
                        'limit' => ['type' => 'integer', 'description' => 'Max devices (default 100, max 500)', 'default' => 100],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_device',
                'description' => 'Full status of one device: identity, reporting/battery/IP state, last 5 status samples, aggregated message stats and current mesh state.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['bt_address' => ['type' => 'string', 'description' => 'Device BT address, e.g. AA:BB:CC:DD:EE:FF']],
                    'required' => ['bt_address'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_device_status_history',
                'description' => 'Recent DeviceStatus samples for one device (newest first): time, battery, SI station, unacked LoRa messages.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'bt_address' => ['type' => 'string'],
                        'minutes' => ['type' => 'integer', 'description' => 'Look-back window in minutes (default 60, max 1440)', 'default' => 60],
                        'limit' => ['type' => 'integer', 'description' => 'Max samples (default 100, max 500)', 'default' => 100],
                    ],
                    'required' => ['bt_address'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_mesh',
                'description' => 'LoRa mesh overview for a competition: snapshot freshness, root health (epoch, allocated addresses, overhead, ack timeout), node state counts, link count and detected issues. include_topology=true adds per-node lines.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'competition_id' => ['type' => 'integer'],
                        'include_topology' => ['type' => 'boolean', 'default' => false],
                        'max_nodes' => ['type' => 'integer', 'description' => 'Max node lines when include_topology=true (default 50, max 200)', 'default' => 50],
                    ],
                    'required' => ['competition_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_monitoring_summary',
                'description' => 'Digest of the whole installation: device counts, devices not reporting / without internet / low battery, per-competition mesh health and message counters. Optionally scoped to one competition.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['competition_id' => ['type' => 'integer', 'description' => 'Scope to one competition']],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'cancel_device_command',
                'description' => "Delete a queued command that hasn't completed yet (pending or in_flight). Refuses if it's already done, since that has a result worth keeping.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['command_id' => ['type' => 'integer']],
                    'required' => ['command_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'set_device_control',
                'description' => "Assign a device to a control point in its own competition. Pass control_id directly for an existing Control, or control_type ('Repeater'/'Receiver') + control_number to find-or-create one. Omit both to clear the device's control assignment.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'bt_address' => ['type' => 'string'],
                        'control_id' => ['type' => 'integer'],
                        'control_type' => ['type' => 'string', 'enum' => ['Repeater', 'Receiver']],
                        'control_number' => ['type' => 'integer'],
                    ],
                    'required' => ['bt_address'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'update_device_description',
                'description' => 'Update a device\'s free-text description. Same access as reading the device (requireDeviceAccess) - competition access or an explicit grant.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'bt_address' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                    ],
                    'required' => ['bt_address', 'description'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_competition',
                'description' => 'Create a new competition. You become its owner (edit access).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string']],
                    'required' => ['name'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'rename_competition',
                'description' => 'Rename a competition you own or have edit access to.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'competition_id' => ['type' => 'integer'],
                        'name' => ['type' => 'string'],
                    ],
                    'required' => ['competition_id', 'name'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'list_controls',
                'description' => "List controls for a competition: id, number, name, description, type, map position. Use this to find a control's id (needed by update_control/delete_control/set_device_control) from its control_number.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['competition_id' => ['type' => 'integer']],
                    'required' => ['competition_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_control',
                'description' => "Add a control point to a competition. control_type defaults to 'Control' (a regular orienteering control); 'Repeater'/'Receiver' are also valid for mesh infrastructure points.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'competition_id' => ['type' => 'integer'],
                        'control_number' => ['type' => 'integer'],
                        'name' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'control_type' => ['type' => 'string', 'enum' => ['Control', 'Repeater', 'Receiver'], 'default' => 'Control'],
                    ],
                    'required' => ['competition_id', 'control_number'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'update_control',
                'description' => "Edit a control's name, description, and/or control_number. Omit a field to leave it unchanged.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'control_id' => ['type' => 'integer'],
                        'name' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'control_number' => ['type' => 'integer'],
                    ],
                    'required' => ['control_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'delete_control',
                'description' => 'Delete a control point. Any device currently pointed at it keeps its stale controlId (same as the existing web behavior - not cleared automatically).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['control_id' => ['type' => 'integer']],
                    'required' => ['control_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'assign_device_to_competition',
                'description' => "Assign a device to a competition. Requires an explicit DeviceAccesses grant for that device on your account - competition access and admin status do not qualify, by design: you can only assign devices you've actually been granted.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'bt_address' => ['type' => 'string'],
                        'competition_id' => ['type' => 'integer'],
                    ],
                    'required' => ['bt_address', 'competition_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_raw_mesh_snapshot',
                'description' => 'Raw root-uploaded mesh topology snapshot for a competition: every allocated address (addr, parent, deviceId hex, neighbours/cost), not just the drawable/resolved devices get_mesh shows. Use this to see ghost/unresolved addresses that get_mesh filters out.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['competition_id' => ['type' => 'integer']],
                    'required' => ['competition_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'list_my_device_access',
                'description' => "Devices explicitly granted to you via DeviceAccesses (not devices you can see through competition ownership/access - use list_devices/list_competitions for those). Never includes other accounts' information such as email addresses.",
                'inputSchema' => ['type' => 'object', 'properties' => (object)[], 'additionalProperties' => false],
            ],
            [
                'name' => 'list_available_device_commands',
                'description' => 'List the commands a device (or, if it has not reported one yet, a sibling device in the same competition) has declared as callable on its own local API: name, path, method, param schema, idempotent flag, description. Call this before queue_device_command to get a valid command_name.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['bt_address' => ['type' => 'string']],
                    'required' => ['bt_address'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'queue_device_command',
                'description' => 'Queue a command for a device to run on its own local API (e.g. restart, a settings change). The device itself, or a relay sibling on its LAN, picks it up on its next long-poll. command_name must be one returned by list_available_device_commands for this device.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'bt_address' => ['type' => 'string'],
                        'command_name' => ['type' => 'string'],
                        'params' => ['type' => 'object', 'description' => "Named values for the command's path placeholders / query params, per its paramsSchema from list_available_device_commands"],
                    ],
                    'required' => ['bt_address', 'command_name'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_device_command',
                'description' => 'Status and result of a previously queued command: pending, in_flight, or done with the local HTTP status/result the device (or relay) reported back.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['command_id' => ['type' => 'integer']],
                    'required' => ['command_id'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    public function call($name, $args) {
        if (!is_array($args)) $args = [];
        switch ($name) {
            case 'list_competitions': return $this->listCompetitions();
            case 'list_devices': return $this->listDevices($args);
            case 'get_device': return $this->getDevice($args);
            case 'get_device_status_history': return $this->getDeviceStatusHistory($args);
            case 'get_mesh': return $this->getMesh($args);
            case 'get_monitoring_summary': return $this->getMonitoringSummary($args);
            case 'cancel_device_command': return $this->cancelDeviceCommand($args);
            case 'set_device_control': return $this->setDeviceControl($args);
            case 'update_device_description': return $this->updateDeviceDescription($args);
            case 'create_competition': return $this->createCompetition($args);
            case 'rename_competition': return $this->renameCompetition($args);
            case 'list_controls': return $this->listControls($args);
            case 'create_control': return $this->createControl($args);
            case 'update_control': return $this->updateControl($args);
            case 'delete_control': return $this->deleteControl($args);
            case 'assign_device_to_competition': return $this->assignDeviceToCompetition($args);
            case 'get_raw_mesh_snapshot': return $this->getRawMeshSnapshot($args);
            case 'list_my_device_access': return $this->listMyDeviceAccess($args);
            case 'list_available_device_commands': return $this->listAvailableDeviceCommands($args);
            case 'queue_device_command': return $this->queueDeviceCommand($args);
            case 'get_device_command': return $this->getDeviceCommand($args);
            default: throw new InvalidArgumentException("Unknown tool: $name");
        }
    }

    private static function intArg($args, $key, $default, $min, $max) {
        $v = $args[$key] ?? $default;
        if (!is_numeric($v)) $v = $default;
        $v = (int)$v;
        return max($min, min($max, $v));
    }

    private static function boolArg($args, $key) {
        $v = $args[$key] ?? false;
        return $v === true || $v === 1 || $v === '1' || $v === 'true';
    }

    private static function strArg($args, $key) {
        $v = $args[$key] ?? '';
        return is_string($v) ? trim($v) : '';
    }

    private static function secondsAgo($seconds) {
        if ($seconds === null || $seconds === '') return '-';
        $s = (int)$seconds;
        if ($s < 0) return 'now';
        if ($s < 60) return $s . 's';
        if ($s < 3600) return intdiv($s, 60) . 'm';
        if ($s < 86400) return intdiv($s, 3600) . 'h';
        return intdiv($s, 86400) . 'd';
    }

    private static function yesNo($v) {
        return $v ? 'yes' : 'no';
    }

    private static function isoOrDash($v) {
        return ($v === null || $v === '') ? '-' : $v;
    }

    private function listCompetitions() {
        $h = $this->helper();
        $rows = $this->isUnrestricted()
            ? $h->GetCompetitionsForUser(0, true)
            : $h->GetCompetitionsForUser($this->principal['userId'], false);
        if (!$rows) return $this->isUnrestricted() ? 'No competitions.' : 'No competitions you have access to.';
        $lines = ['Competitions (' . count($rows) . '):'];
        foreach ($rows as $r) {
            $lines[] = '#' . $r['id'] . ' ' . $r['name'] . ' (access ' . $r['accessRole'] . ', created ' . self::isoOrDash($r['createdTime']) . ')';
        }
        return implode("\n", $lines);
    }

    private function devicesWithAges($competitionId, $limit) {
        $h = $this->helper();
        $devices = $h->GetDevicesViewRows('', $competitionId === null ? '' : $competitionId, ' ORDER BY Devices.BTAddress', 'LIMIT ' . ($limit + 1), $this->visibleToUserId());
        $ages = [];
        foreach ($h->QueryAll("SELECT BTAddress, TIMESTAMPDIFF(SECOND, reportTime, NOW()) reportAge, TIMESTAMPDIFF(SECOND, connectedToInternetTime, NOW()) netAge FROM Devices") as $row) {
            $ages[$row['BTAddress']] = $row;
        }
        return [$devices, $ages];
    }

    private static function isTroubled($d) {
        $batt = (int)$d->batteryLevel;
        return !$d->recentlyReported || !$d->connectedToInternet || $d->batteryIsLow == 1 || ($batt > 0 && $batt < 20);
    }

    private function listDevices($args) {
        $competitionId = isset($args['competition_id']) ? self::intArg($args, 'competition_id', 0, 1, PHP_INT_MAX) : null;
        $onlyIssues = self::boolArg($args, 'only_issues');
        $limit = self::intArg($args, 'limit', 100, 1, 500);

        if ($competitionId !== null) $this->requireCompetitionAccess($competitionId);
        list($devices, $ages) = $this->devicesWithAges($competitionId, $limit);
        $truncated = count($devices) > $limit;
        if ($truncated) $devices = array_slice($devices, 0, $limit);

        if ($onlyIssues) $devices = array_values(array_filter($devices, function ($d) { return self::isTroubled($d); }));

        $header = 'Devices' . ($competitionId === null ? '' : ' (competition ' . $competitionId . ')') . ($onlyIssues ? ', issues only' : '') . ': ' . count($devices) . ' listed' . ($truncated ? ' (truncated at ' . $limit . ', narrow with competition_id)' : '');
        if (!$devices) return $header . "\nNo devices match.";

        $lines = [$header];
        foreach ($devices as $d) {
            $age = $ages[$d->BTAddress] ?? [];
            $batt = (int)$d->batteryLevel;
            $lines[] = $d->BTAddress
                . ' "' . $d->name . '"'
                . ' ctrl=' . self::isoOrDash($d->controlNumber)
                . ' comp=' . self::isoOrDash($d->competitionId)
                . ' batt=' . ($batt > 0 ? $batt . '%' : '?')
                . ' low=' . self::yesNo($d->batteryIsLow == 1)
                . ' rep=' . self::secondsAgo($age['reportAge'] ?? null)
                . ' net=' . self::secondsAgo($age['netAge'] ?? null)
                . ' ip=' . self::isoOrDash($d->publicIPAddress)
                . ' lanip=' . self::isoOrDash($d->localIPAddress)
                . ' v=' . self::isoOrDash($d->wirocPythonVersion);
        }
        return implode("\n", $lines);
    }

    private function getDevice($args) {
        $btAddress = self::strArg($args, 'bt_address');
        if ($btAddress === '') throw new InvalidArgumentException('bt_address is required');
        $this->requireDeviceAccess($btAddress);
        $h = $this->helper();

        $rows = $h->QueryAll("SELECT d.*,
                TIMESTAMPDIFF(SECOND, d.reportTime, NOW()) reportAge,
                TIMESTAMPDIFF(SECOND, d.connectedToInternetTime, NOW()) netAge,
                TIMESTAMPDIFF(SECOND, d.ipAddressTime, NOW()) ipAge,
                s.batteryLevel, s.createdTime batteryLevelTime,
                TIMESTAMPDIFF(SECOND, s.createdTime, NOW()) batteryAge
            FROM Devices d
            LEFT JOIN DeviceStatuses s ON s.Id = (SELECT Id FROM DeviceStatuses WHERE BTAddress = d.BTAddress ORDER BY createdTime DESC LIMIT 1)
            WHERE d.BTAddress = :btAddress", ['btAddress' => $btAddress]);
        if (!$rows) throw new InvalidArgumentException("No device with BTAddress $btAddress");
        $d = $rows[0];

        $lines = [];
        $lines[] = $d['BTAddress'] . ' "' . $d['name'] . '"';
        $lines[] = 'competition=' . self::isoOrDash($d['competitionId']) . ' control=' . self::isoOrDash($d['controlId']) . ' relayPathNo=' . self::isoOrDash($d['relayPathNo']) . ' description="' . self::isoOrDash($d['description']) . '"';
        $lines[] = 'reporting=' . self::yesNo($d['reportAge'] !== null) . ' (' . self::secondsAgo($d['reportAge']) . ' ago)'
            . ' internet=' . self::yesNo($d['netAge'] !== null) . ' (' . self::secondsAgo($d['netAge']) . ' ago)'
            . ' battery=' . ($d['batteryLevel'] === null ? '?' : $d['batteryLevel'] . '%') . ' (' . self::secondsAgo($d['batteryAge']) . ' ago)'
            . ' low=' . self::yesNo($d['batteryIsLow'] == 1);
        $lines[] = 'ip: public=' . self::isoOrDash($d['publicIPAddress'] ?? null) . ' lan=' . self::isoOrDash($d['localIPAddress'] ?? null) . ' updated=' . self::secondsAgo($d['ipAge'] ?? null) . ' ago';
        $lines[] = 'versions: python=' . self::isoOrDash($d['wirocPythonVersion']) . ' ble=' . self::isoOrDash($d['wirocBLEAPIVersion']) . ' hw=' . self::isoOrDash($d['hardwareVersion']);

        $statuses = $h->QueryAll("SELECT createdTime, batteryLevel, siStationNumber, noOfLoraMsgSentNotAcked, allLoraPunchesSentOK
            FROM DeviceStatuses WHERE BTAddress = :btAddress ORDER BY createdTime DESC LIMIT 5", ['btAddress' => $btAddress]);
        $lines[] = 'Last ' . count($statuses) . ' status sample(s):' . ($statuses ? '' : ' none');
        foreach ($statuses as $s) {
            $lines[] = '  ' . $s['createdTime'] . ' batt=' . self::isoOrDash($s['batteryLevel']) . '% si=' . self::isoOrDash($s['siStationNumber']) . ' notAcked=' . self::isoOrDash($s['noOfLoraMsgSentNotAcked']) . ' allPunchesOK=' . self::isoOrDash($s['allLoraPunchesSentOK']);
        }

        $stats = $h->QueryAll("SELECT MessageStats.adapterInstance, MessageStats.messageType,
                (SELECT ims.status FROM MessageStats ims WHERE ims.BTAddress = MessageStats.BTAddress
                    AND ims.adapterInstance = MessageStats.adapterInstance AND ims.messageType = MessageStats.messageType
                    ORDER BY ims.createdTime DESC LIMIT 1) AS status,
                SUM(MessageStats.noOfMessages) AS noOfMessages, MAX(MessageStats.updateTime) AS updateTime
            FROM MessageStats WHERE MessageStats.BTAddress = :btAddress
            GROUP BY MessageStats.BTAddress, MessageStats.adapterInstance, MessageStats.messageType
            ORDER BY MessageStats.adapterInstance, MessageStats.messageType", ['btAddress' => $btAddress]);
        $lines[] = 'Message stats (' . count($stats) . '):' . ($stats ? '' : ' none');
        foreach ($stats as $s) {
            $lines[] = '  ' . self::isoOrDash($s['adapterInstance']) . '/' . self::isoOrDash($s['messageType']) . ' status=' . self::isoOrDash($s['status']) . ' count=' . self::isoOrDash($s['noOfMessages']) . ' updated=' . self::isoOrDash($s['updateTime']);
        }

        $mesh = $h->QueryAll("SELECT * FROM MeshStates WHERE BTAddress = :btAddress", ['btAddress' => $btAddress]);
        if ($mesh) {
            $m = $mesh[0];
            $lines[] = 'Mesh state: deviceId=' . self::isoOrDash($m['deviceId']) . ' addr=' . self::isoOrDash($m['addr']) . ' state=' . self::isoOrDash($m['state']) . ' parent=' . self::isoOrDash($m['parentAddr'])
                . ' hops=' . self::isoOrDash($m['hopCount']) . ' cost=' . self::isoOrDash($m['pathCost']) . ' neighbours=' . self::isoOrDash($m['neighbourCount'])
                . ' txq=' . self::isoOrDash($m['transmitQueue']) . ' txOk=' . self::isoOrDash($m['txOk']) . ' txBusy=' . self::isoOrDash($m['txBusy'])
                . ' alloc=' . self::isoOrDash($m['allocatedAddresses']) . ' epoch=' . self::isoOrDash($m['epoch']) . ' overhead=' . self::isoOrDash($m['overheadPercent']) . '%'
                . ' ackTimeout=' . self::isoOrDash($m['ackTimeoutMs']) . 'ms standby=' . self::yesNo($m['standby'] == 1)
                . ' (updated ' . self::isoOrDash($m['updateTime']) . ')';
            if (isset($m['txHost']) || isset($m['rxDownlink'])) {
                $lines[] = 'Uplink: txHost=' . self::isoOrDash($m['txHost'] ?? null) . ' rxDownlink=' . self::isoOrDash($m['rxDownlink'] ?? null);
            }
            if (isset($m['unknownType']) && (int)$m['unknownType'] > 0) {
                $lines[] = 'Unknown source: type=' . self::isoOrDash($m['unknownType'])
                    . ' devid=' . self::isoOrDash($m['unknownDeviceId'])
                    . ' lastHop=' . self::isoOrDash($m['unknownLastHop'])
                    . ' src=' . self::isoOrDash($m['unknownSrc'] ?? null)
                    . ' plen=' . self::isoOrDash($m['unknownPlen'] ?? null)
                    . ' rssi=' . self::isoOrDash($m['unknownRssi'])
                    . ' snr=' . self::isoOrDash($m['unknownSnr'])
                    . ' ageMs=' . self::isoOrDash($m['unknownAgeMs']);
            }
        } else {
            $lines[] = 'Mesh state: none';
        }

        return implode("\n", $lines);
    }

    private function getDeviceStatusHistory($args) {
        $btAddress = self::strArg($args, 'bt_address');
        if ($btAddress === '') throw new InvalidArgumentException('bt_address is required');
        $minutes = self::intArg($args, 'minutes', 60, 1, 1440);
        $limit = self::intArg($args, 'limit', 100, 1, 500);
        $this->requireDeviceAccess($btAddress);

        $rows = $this->helper()->QueryAll("SELECT createdTime, batteryLevel, siStationNumber, noOfLoraMsgSentNotAcked, allLoraPunchesSentOK
            FROM DeviceStatuses WHERE BTAddress = :btAddress
              AND createdTime >= NOW() - INTERVAL $minutes MINUTE
            ORDER BY createdTime DESC LIMIT $limit", ['btAddress' => $btAddress]);

        $lines = ["Status history for $btAddress (last $minutes min, " . count($rows) . ' samples):'];
        if (!$rows) return $lines[0] . "\nNo samples in that window.";
        foreach ($rows as $s) {
            $lines[] = $s['createdTime'] . ' batt=' . self::isoOrDash($s['batteryLevel']) . '% si=' . self::isoOrDash($s['siStationNumber'])
                . ' notAcked=' . self::isoOrDash($s['noOfLoraMsgSentNotAcked']) . ' allPunchesOK=' . self::isoOrDash($s['allLoraPunchesSentOK']);
        }
        return implode("\n", $lines);
    }

    private function getMesh($args) {
        $competitionId = self::intArg($args, 'competition_id', 0, 1, PHP_INT_MAX);
        $includeTopology = self::boolArg($args, 'include_topology');
        $maxNodes = self::intArg($args, 'max_nodes', 50, 1, 200);
        $this->requireCompetitionAccess($competitionId);
        $h = $this->helper();

        $topo = $h->BuildCompetitionMeshTopology($competitionId);
        $lines = [];
        if ($topo['updatedTime'] === null) {
            return "Mesh competition $competitionId: no fresh root mesh snapshot (within 10 minutes).\n"
                . 'Check that the root device is running and reporting MeshTopology/MeshState.';
        }

        $ageRow = $h->QueryAll("SELECT TIMESTAMPDIFF(SECOND, MAX(m.updateTime), NOW()) ageSeconds
            FROM MeshTopologies m JOIN Devices d ON d.BTAddress = m.BTAddress
            WHERE d.competitionId = :competitionId AND m.isRoot = 1", ['competitionId' => $competitionId]);
        $age = $ageRow ? $ageRow[0]['ageSeconds'] : null;
        $lines[] = "Mesh competition $competitionId: fresh root snapshot, server age " . self::secondsAgo($age);

        $rootBT = null;
        $counts = [0 => 0, 1 => 0, 2 => 0, 'none' => 0];
        $maxCost = null;
        $unresolvedParent = [];
        foreach ($topo['nodes'] as $n) {
            if ($n['isRoot']) $rootBT = $n['BTAddress'];
            $key = $n['state'] === null ? 'none' : (int)$n['state'];
            if (!isset($counts[$key])) $counts[$key] = 0;
            $counts[$key]++;
            if ($n['pathCost'] !== null && ($maxCost === null || $n['pathCost'] > $maxCost)) $maxCost = $n['pathCost'];
            if (!$n['isRoot'] && $n['state'] === 2 && $n['parentBTAddress'] === null && $n['hopCount'] !== null && $n['hopCount'] > 1) {
                $unresolvedParent[] = $n['BTAddress'];
            }
        }

        $lines[] = 'root=' . self::isoOrDash($rootBT);
        $lines[] = 'health: ' . ($topo['health'] === null
            ? 'unknown (no fresh MeshState row for the root; epoch/overhead unavailable)'
            : 'epoch=' . self::isoOrDash($topo['health']['epoch'])
                . ' allocVersion=' . self::isoOrDash($topo['health']['allocVersion'])
                . ' allocatedAddresses=' . self::isoOrDash($topo['health']['allocatedAddresses'])
                . ' overhead=' . self::isoOrDash($topo['health']['overheadPercent']) . '%'
                . ' ackTimeout=' . self::isoOrDash($topo['health']['ackTimeoutMs']) . 'ms');
        $lines[] = 'nodes=' . count($topo['nodes']) . ' (root=' . ($rootBT === null ? 0 : 1) . ', state2/joined=' . ($counts[2] ?? 0) . ', state1/joining=' . ($counts[1] ?? 0) . ', state0/unassigned=' . ($counts[0] ?? 0) . ', no-state=' . $counts['none'] . ')';
        $lines[] = 'links=' . count($topo['links']) . ', maxPathCost=' . self::isoOrDash($maxCost);

        $issues = [];
        if ($topo['health'] === null) $issues[] = 'root MeshState missing or stale';
        if (($counts[1] ?? 0) > 0) $issues[] = ($counts[1]) . ' node(s) joining (state=1)';
        if (($counts[0] ?? 0) > 0) $issues[] = ($counts[0]) . ' node(s) unassigned (state=0)';
        if ($counts['none'] > 0) $issues[] = $counts['none'] . ' node(s) with no fresh MeshState row';
        if ($unresolvedParent) $issues[] = 'parent unresolved for ' . implode(', ', $unresolvedParent);
        if ($topo['health'] !== null && $topo['health']['allocatedAddresses'] !== null && $topo['health']['allocatedAddresses'] > count($topo['nodes'])) {
            $issues[] = 'root reports ' . $topo['health']['allocatedAddresses'] . ' allocated addresses but only ' . count($topo['nodes']) . ' node(s) are drawable (devices without map position are hidden; may also be stale allocations - compare allocVersion across repeated calls: unchanged means this read just caught a polling-timing gap, changed means the allocation table is genuinely still moving)';
        }
        foreach (($topo['conflicts'] ?? []) as $c) {
            $names = array_map(function ($d) {
                return $d['deviceName'] ?: $d['deviceId'];
            }, $c['devices']);
            $issues[] = 'addr ' . $c['addr'] . ' claimed by ' . implode(' and ', $names);
        }
        $lines[] = 'issues: ' . ($issues ? implode('; ', $issues) : 'none');

        if ($includeTopology) {
            $shown = array_slice($topo['nodes'], 0, $maxNodes);
            $lines[] = 'topology (' . count($shown) . ' of ' . count($topo['nodes']) . ' nodes, sorted by hop count):';
            foreach ($shown as $n) {
                $lines[] = '  hop=' . self::isoOrDash($n['hopCount']) . ' addr=' . $n['BTAddress'] . ' "' . $n['deviceName'] . '"'
                    . ' ctrl=' . self::isoOrDash($n['controlNumber'])
                    . ' state=' . self::isoOrDash($n['state'])
                    . ' parent=' . self::isoOrDash($n['parentBTAddress'])
                    . ' cost=' . self::isoOrDash($n['pathCost'])
                    . ' txq=' . self::isoOrDash($n['transmitQueue'])
                    . ' txOk=' . self::isoOrDash($n['txOk'])
                    . ' txBusy=' . self::isoOrDash($n['txBusy'])
                    . ' standby=' . self::yesNo($n['standby'])
                    . ' reported=' . self::yesNo($n['recentlyReported'])
                    . ' net=' . self::yesNo($n['connectedToInternet']);
            }
        }

        return implode("\n", $lines);
    }

    private function getMonitoringSummary($args) {
        $competitionId = isset($args['competition_id']) ? self::intArg($args, 'competition_id', 0, 1, PHP_INT_MAX) : null;
        if ($competitionId !== null) $this->requireCompetitionAccess($competitionId);
        $h = $this->helper();
        $now = $h->QueryAll("SELECT NOW() now");
        $lines = ['WiRoc monitoring summary' . ($competitionId === null ? ' (all competitions)' : ' (competition ' . $competitionId . ')')
            . ($this->isUnrestricted() ? '' : ', scoped to your access')
            . ' at ' . ($now ? $now[0]['now'] : '?')];

        list($devices, $ages) = $this->devicesWithAges($competitionId, 500);
        $notReporting = [];
        $noInternet = [];
        $lowBattery = [];
        $weakBattery = [];
        foreach ($devices as $d) {
            $age = $ages[$d->BTAddress] ?? [];
            $batt = (int)$d->batteryLevel;
            if (!$d->recentlyReported) $notReporting[] = $d->BTAddress . ' (' . self::secondsAgo($age['reportAge'] ?? null) . ' ago)';
            if (!$d->connectedToInternet) $noInternet[] = $d->BTAddress;
            if ($d->batteryIsLow == 1) $lowBattery[] = $d->BTAddress;
            elseif ($batt > 0 && $batt < 20) $weakBattery[] = $d->BTAddress . " ($batt%)";
        }
        $lines[] = 'devices: ' . count($devices) . ' total, ' . count($notReporting) . ' not reporting, ' . count($noInternet) . ' without internet, '
            . count($lowBattery) . ' low battery, ' . count($weakBattery) . ' below 20%' . (count($devices) >= 500 ? ' (500 shown, likely truncated)' : '');
        if ($notReporting) $lines[] = '  not reporting: ' . implode(', ', array_slice($notReporting, 0, 20));
        if ($lowBattery) $lines[] = '  low battery: ' . implode(', ', array_slice($lowBattery, 0, 20));
        if ($weakBattery) $lines[] = '  below 20%: ' . implode(', ', array_slice($weakBattery, 0, 20));

        $compSql = "SELECT DISTINCT c.id, c.name FROM Competitions c JOIN Devices d ON d.competitionId = c.id";
        $compArgs = [];
        $compConditions = [];
        if ($competitionId !== null) {
            $compConditions[] = 'c.id = :competitionId';
            $compArgs['competitionId'] = $competitionId;
        }
        if (!$this->isUnrestricted()) {
            $visibleIds = array_map(function ($c) { return (int)$c['id']; }, $h->GetCompetitionsForUser($this->principal['userId'], false));
            $compConditions[] = 'c.id IN (' . implode(',', $visibleIds ?: [0]) . ')';
        }
        if ($compConditions) $compSql .= ' WHERE ' . implode(' AND ', $compConditions);
        $compSql .= ' ORDER BY c.id';
        $competitions = $h->QueryAll($compSql, $compArgs);
        $shown = array_slice($competitions, 0, 10);
        $lines[] = 'mesh:';
        if (!$shown) $lines[] = '  no competitions with devices';
        foreach ($shown as $c) {
            $topo = $h->BuildCompetitionMeshTopology($c['id']);
            if ($topo['updatedTime'] === null) {
                $lines[] = '  #' . $c['id'] . ' ' . $c['name'] . ': no fresh root mesh snapshot';
                continue;
            }
            $health = $topo['health'];
            $lines[] = '  #' . $c['id'] . ' ' . $c['name'] . ': ' . count($topo['nodes']) . ' nodes, links=' . count($topo['links']) . ', '
                . ($health === null ? 'root health unknown' : 'root epoch=' . self::isoOrDash($health['epoch']) . ' allocated=' . self::isoOrDash($health['allocatedAddresses']) . ' overhead=' . self::isoOrDash($health['overheadPercent']) . '%');
        }
        if (count($competitions) > count($shown)) {
            $lines[] = '  (' . (count($competitions) - count($shown)) . ' more competition(s) not shown; pass competition_id)';
        }

        $stats = $h->QueryAll("SELECT COUNT(*) adapterRows, IFNULL(SUM(noOfMessages),0) noOfMessages FROM MessageStats WHERE updateTime >= NOW() - INTERVAL 60 MINUTE");
        $s = $stats ? $stats[0] : null;
        $lines[] = 'messages: ' . ($s ? $s['adapterRows'] : 0) . ' adapter counter(s) updated in the last 60 min, cumulative total ' . ($s ? $s['noOfMessages'] : 0) . ' (counters are cumulative per adapter/message type, not per hour)';

        return implode("\n", $lines);
    }

    /**
     * Devices granted to this user via DeviceAccesses, scoped to UserId so it can never surface another
     * account's grants, and deliberately not joining Users - no email or other account's data goes out.
     * Deliberately NOT gated by isUnrestricted()/isAdmin: an admin's own token still has its own real
     * DeviceAccesses rows (if any), and this tool is specifically about that table, not general visibility.
     */
    private function cancelDeviceCommand($args) {
        $commandId = self::intArg($args, 'command_id', 0, 1, PHP_INT_MAX);
        if ($commandId === 0) throw new InvalidArgumentException('command_id is required');

        $rows = $this->helper()->QueryAll("SELECT targetBTAddress, status FROM DeviceCommands WHERE id = :id", ['id' => $commandId]);
        if (!$rows) throw new InvalidArgumentException("No command with id $commandId");
        $this->requireDeviceAccess($rows[0]['targetBTAddress']);

        $this->helper()->CancelDeviceCommand($commandId);
        return "Cancelled command #$commandId for {$rows[0]['targetBTAddress']}.";
    }

    private function setDeviceControl($args) {
        $btAddress = self::strArg($args, 'bt_address');
        if ($btAddress === '') throw new InvalidArgumentException('bt_address is required');
        $this->requireDeviceAccess($btAddress);

        $controlId = isset($args['control_id']) && is_numeric($args['control_id']) ? (int)$args['control_id'] : null;
        $controlType = self::strArg($args, 'control_type');
        $controlType = $controlType === '' ? null : $controlType;
        $controlNumber = isset($args['control_number']) && is_numeric($args['control_number']) ? (int)$args['control_number'] : null;

        $this->helper()->SetDeviceControl($btAddress, $controlId, $controlType, $controlNumber);
        return ($controlId === null && $controlType === null)
            ? "Cleared control assignment for $btAddress."
            : "Updated control assignment for $btAddress.";
    }

    private function updateDeviceDescription($args) {
        $btAddress = self::strArg($args, 'bt_address');
        if ($btAddress === '') throw new InvalidArgumentException('bt_address is required');
        $description = isset($args['description']) && is_string($args['description']) ? $args['description'] : '';
        $this->requireDeviceAccess($btAddress);
        $this->helper()->UpdateDeviceDescription($btAddress, $description);
        return "Updated description for $btAddress.";
    }

    private function createCompetition($args) {
        $name = self::strArg($args, 'name');
        if ($name === '') throw new InvalidArgumentException('name is required');
        if ($this->principal === null) throw new InvalidArgumentException('A specific account is required to create a competition');
        $id = $this->helper()->CreateCompetition($name, (int)$this->principal['userId']);
        return "Created competition #$id \"$name\".";
    }

    private function renameCompetition($args) {
        $competitionId = self::intArg($args, 'competition_id', 0, 1, PHP_INT_MAX);
        $name = self::strArg($args, 'name');
        if ($competitionId === 0) throw new InvalidArgumentException('competition_id is required');
        if ($name === '') throw new InvalidArgumentException('name is required');
        $this->requireCompetitionEditAccess($competitionId);
        $this->helper()->RenameCompetition($competitionId, $name);
        return "Renamed competition #$competitionId to \"$name\".";
    }

    private function listControls($args) {
        $competitionId = self::intArg($args, 'competition_id', 0, 1, PHP_INT_MAX);
        if ($competitionId === 0) throw new InvalidArgumentException('competition_id is required');
        $this->requireCompetitionAccess($competitionId);

        $rows = $this->helper()->QueryAll(
            "SELECT id, controlNumber, name, description, controlType, mapX, mapY FROM Controls WHERE competitionId = :competitionId ORDER BY controlType, controlNumber",
            ['competitionId' => $competitionId]
        );
        if (!$rows) return "No controls in competition #$competitionId.";

        $lines = ["Controls in competition #$competitionId (" . count($rows) . "):"];
        foreach ($rows as $r) {
            $lines[] = 'id=' . $r['id'] . ' ' . self::isoOrDash($r['controlType']) . ' ' . $r['controlNumber']
                . ' "' . self::isoOrDash($r['name']) . '"'
                . (!empty($r['description']) ? ' - ' . $r['description'] : '')
                . ' map=' . ($r['mapX'] !== null ? round($r['mapX'], 1) . ',' . round($r['mapY'], 1) : '-');
        }
        return implode("\n", $lines);
    }

    private function createControl($args) {
        $competitionId = self::intArg($args, 'competition_id', 0, 1, PHP_INT_MAX);
        if ($competitionId === 0) throw new InvalidArgumentException('competition_id is required');
        $controlNumber = self::intArg($args, 'control_number', -1, 0, PHP_INT_MAX);
        if (!isset($args['control_number'])) throw new InvalidArgumentException('control_number is required');

        $name = self::strArg($args, 'name');
        $description = self::strArg($args, 'description');
        $controlType = self::strArg($args, 'control_type');
        $controlType = $controlType === '' ? 'Control' : $controlType;
        if (!in_array($controlType, ['Control', 'Repeater', 'Receiver'], true)) {
            throw new InvalidArgumentException("control_type must be 'Control', 'Repeater' or 'Receiver'");
        }

        $this->requireCompetitionEditAccess($competitionId);
        $id = $this->helper()->CreateControl($competitionId, $controlNumber, $name !== '' ? $name : null, $description !== '' ? $description : null, $controlType);
        return "Created control #$id (number $controlNumber) in competition #$competitionId.";
    }

    private function updateControl($args) {
        $controlId = self::intArg($args, 'control_id', 0, 1, PHP_INT_MAX);
        if ($controlId === 0) throw new InvalidArgumentException('control_id is required');

        $rows = $this->helper()->QueryAll("SELECT competitionId FROM Controls WHERE id = :id", ['id' => $controlId]);
        if (!$rows) throw new InvalidArgumentException("No control with id $controlId");
        $this->requireCompetitionEditAccess((int)$rows[0]['competitionId']);

        $name = array_key_exists('name', $args) ? self::strArg($args, 'name') : null;
        $description = array_key_exists('description', $args) ? self::strArg($args, 'description') : null;
        $controlNumber = isset($args['control_number']) && is_numeric($args['control_number']) ? (int)$args['control_number'] : null;

        $this->helper()->UpdateControl($controlId, $name, $description, $controlNumber);
        return "Updated control #$controlId.";
    }

    private function deleteControl($args) {
        $controlId = self::intArg($args, 'control_id', 0, 1, PHP_INT_MAX);
        if ($controlId === 0) throw new InvalidArgumentException('control_id is required');

        $rows = $this->helper()->QueryAll("SELECT competitionId FROM Controls WHERE id = :id", ['id' => $controlId]);
        if (!$rows) throw new InvalidArgumentException("No control with id $controlId");
        $this->requireCompetitionEditAccess((int)$rows[0]['competitionId']);

        $this->helper()->DeleteControl($controlId);
        return "Deleted control #$controlId.";
    }

    private function assignDeviceToCompetition($args) {
        $btAddress = self::strArg($args, 'bt_address');
        $competitionId = self::intArg($args, 'competition_id', 0, 1, PHP_INT_MAX);
        if ($btAddress === '') throw new InvalidArgumentException('bt_address is required');
        if ($competitionId === 0) throw new InvalidArgumentException('competition_id is required');
        $this->requireExplicitDeviceGrant($btAddress);
        $this->requireCompetitionEditAccess($competitionId);
        $this->helper()->AssignDeviceToCompetition($btAddress, $competitionId, (int)$this->principal['userId']);
        return "Assigned device $btAddress to competition #$competitionId.";
    }

    private function getRawMeshSnapshot($args) {
        $competitionId = self::intArg($args, 'competition_id', 0, 1, PHP_INT_MAX);
        if ($competitionId === 0) throw new InvalidArgumentException('competition_id is required');
        $this->requireCompetitionAccess($competitionId);

        $snapshot = $this->helper()->GetRawMeshSnapshot($competitionId);
        if ($snapshot === null) return "No fresh root snapshot for competition #$competitionId.";

        $lines = ["Raw mesh snapshot: root=" . $snapshot['rootBTAddress'] . " snapshotTime=" . $snapshot['snapshotTime'] . " updateTime=" . $snapshot['updateTime'] . " nodes=" . count($snapshot['nodes'])];
        foreach ($snapshot['nodes'] as $n) {
            $neighbours = [];
            if (!empty($n['neighbours']) && is_array($n['neighbours'])) {
                foreach ($n['neighbours'] as $nb) {
                    $neighbours[] = ($nb['addr'] ?? '?') . '@cost' . ($nb['cost'] ?? '?');
                }
            }
            $lines[] = 'addr=' . ($n['addr'] ?? '?') . ' deviceId=' . ($n['deviceId'] ?? '?') . ' parent=' . ($n['parent'] ?? 0)
                . (isset($n['hopCount']) ? ' hopCount=' . $n['hopCount'] : '')
                . (isset($n['ageMs']) ? ' ageMs=' . $n['ageMs'] . ((int)$n['ageMs'] === 4294967295 ? ' (never reported)' : '') : '')
                . ' neighbours=[' . implode(', ', $neighbours) . ']';
        }
        return implode("\n", $lines);
    }

    private function listMyDeviceAccess($args) {
        if ($this->principal === null) {
            return "No specific account on this connection - DeviceAccesses is scoped per user, so there's nothing to show.";
        }
        $rows = $this->helper()->QueryAll(
            "SELECT da.BTAddress, d.name AS deviceName, d.competitionId, da.GrantedAt
             FROM DeviceAccesses da
             LEFT JOIN Devices d ON d.BTAddress = da.BTAddress
             WHERE da.UserId = :userId
             ORDER BY da.BTAddress",
            ['userId' => (int)$this->principal['userId']]
        );
        if (!$rows) return "No devices explicitly granted to you via DeviceAccesses (you may still see devices through competition access - see list_devices/list_competitions).";

        $lines = ["Devices granted to you via DeviceAccesses (" . count($rows) . "):"];
        foreach ($rows as $r) {
            $lines[] = $r['BTAddress'] . ' "' . self::isoOrDash($r['deviceName']) . '"'
                . ' competition=' . self::isoOrDash($r['competitionId'])
                . ' granted=' . self::isoOrDash($r['GrantedAt']);
        }
        return implode("\n", $lines);
    }

    private function listAvailableDeviceCommands($args) {
        $btAddress = self::strArg($args, 'bt_address');
        if ($btAddress === '') throw new InvalidArgumentException('bt_address is required');
        $this->requireDeviceAccess($btAddress);

        $catalog = $this->helper()->GetCommandCatalog($btAddress);
        $commands = is_array($catalog) ? ($catalog['commands'] ?? $catalog) : [];
        if (!$commands) return "No commands available for $btAddress (it hasn't reported a catalog, and no sibling device in its competition has either).";

        $lines = ["Available commands for $btAddress (" . count($commands) . "):"];
        foreach ($commands as $c) {
            $lines[] = '- ' . ($c['name'] ?? '?') . ' [' . ($c['method'] ?? 'GET') . ' ' . ($c['path'] ?? '?') . ']'
                . ' idempotent=' . self::yesNo(!empty($c['idempotent']))
                . (!empty($c['description']) ? ' - ' . $c['description'] : '');
        }
        return implode("\n", $lines);
    }

    private function queueDeviceCommand($args) {
        $btAddress = self::strArg($args, 'bt_address');
        $commandName = self::strArg($args, 'command_name');
        if ($btAddress === '') throw new InvalidArgumentException('bt_address is required');
        if ($commandName === '') throw new InvalidArgumentException('command_name is required');
        $this->requireDeviceAccess($btAddress);

        // mcp.php decodes JSON-RPC without the assoc flag, so a nested object like params arrives as
        // stdClass, not an array - round-trip through json to normalize either shape into a plain array.
        $params = isset($args['params']) ? json_decode(json_encode($args['params']), true) : null;
        $createdByUserId = $this->isUnrestricted() ? null : (int)$this->principal['userId'];
        $commandId = $this->helper()->QueueDeviceCommand($btAddress, $commandName, $params, $createdByUserId);
        return "Queued command '$commandName' for $btAddress as command_id=$commandId. Use get_device_command to check its result.";
    }

    private function getDeviceCommand($args) {
        $commandId = self::intArg($args, 'command_id', 0, 1, PHP_INT_MAX);
        if ($commandId === 0) throw new InvalidArgumentException('command_id is required');

        $rows = $this->helper()->QueryAll("SELECT * FROM DeviceCommands WHERE id = :id", ['id' => $commandId]);
        if (!$rows) throw new InvalidArgumentException("No command with id $commandId");
        $c = $rows[0];
        $this->requireDeviceAccess($c['targetBTAddress']);

        $lines = ["Command #$commandId: {$c['commandName']} -> {$c['targetBTAddress']} status={$c['status']}"];
        $lines[] = 'queued=' . self::isoOrDash($c['createdTime']) . ' delivered=' . self::isoOrDash($c['deliveredTime']) . ' poller=' . self::isoOrDash($c['pollerBTAddress']);
        if ($c['status'] === 'done') {
            $lines[] = 'result: status=' . self::isoOrDash($c['resultStatus']) . ' at ' . self::isoOrDash($c['resultTime']);
            if (!empty($c['resultText'])) $lines[] = $c['resultText'];
        }
        return implode("\n", $lines);
    }
}
