<?php

declare(strict_types=1);

/**
 * UI protocol and configuration validation for both read-only Energy modules.
 * The HTML-SDK channel is authenticated by the Symcon visualization.
 * No foreign variable, archive record, or device register is ever written.
 */
final class SEMVisualDashboard
{
    private const MAX_REQUEST_BYTES = 80000;
    private const MAX_CONFIG_ROWS = 60;

    public static function render(string $kind, array $state): string
    {
        $file = dirname(__DIR__) . '/libs/dashboard.html';
        $html = file_get_contents($file);
        if ($html === false) {
            throw new RuntimeException('Dashboard-Datei fehlt: ' . $file);
        }
        $initial = json_encode(['kind' => $kind, 'state' => $state],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
        return str_replace('/*__SEM_BOOTSTRAP__*/null', $initial, $html);
    }

    /** Transform the existing, authoritative Symcon configuration form into UI fields. */
    public static function fieldsFromForm(string $rawForm, string $kind): array
    {
        $form = json_decode($rawForm, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($form)) {
            throw new RuntimeException('Ungueltiges Konfigurationsformular');
        }
        $sections = [];
        $makeSection = static function (string $title) use (&$sections): int {
            $sections[] = ['title' => $title, 'fields' => [], 'notes' => []];
            return count($sections) - 1;
        };
        $defaultSection = $makeSection($kind === 'analyzer' ? 'Archiv & automatische Analyse' : 'Allgemeine Einstellungen');
        $walk = function (array $nodes, int $section) use (&$walk, &$sections, $makeSection, $kind): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) { continue; }
                $type = (string)($node['type'] ?? '');
                if ($type === 'ExpansionPanel') {
                    $child = $makeSection((string)($node['caption'] ?? 'Einstellungen'));
                    $walk($node['items'] ?? [], $child);
                    continue;
                }
                if ($type === 'Label') {
                    $note = trim((string)($node['caption'] ?? ''));
                    if ($note !== '') {
                        $sections[$section]['notes'][] = $note;
                    }
                    continue;
                }
                $name = (string)($node['name'] ?? '');
                if ($name === '') { continue; }
                $targetSection = $section;
                if ($kind === 'analyzer') {
                    if (preg_match('/^(HousePower|WallboxPower|GridPower|WasherPower|DryerPower|PvPower|OutsideC|HotWaterC|HotWaterTargetC|FlowC|ReturnC|BydSoc|BydPower|EcoSoc|EcoPower|HeatPumpHours)(Variable|Scale)$/', $name)) {
                        $targetSection = -1;
                        foreach ($sections as $index => $existing) {
                            if ($existing['title'] === 'Messquellen aus dem Archiv') { $targetSection = $index; break; }
                        }
                        if ($targetSection === -1) { $targetSection = $makeSection('Messquellen aus dem Archiv'); }
                    } elseif (in_array($name, ['AdditionalArchivedSources','PlausibilityOverrides'], true)) {
                        $label = $name === 'AdditionalArchivedSources' ? 'Historische Ersatzvariablen' : 'Individuelle Plausibilitätsgrenzen';
                        $targetSection = -1;
                        foreach ($sections as $index => $existing) {
                            if ($existing['title'] === $label) { $targetSection = $index; break; }
                        }
                        if ($targetSection === -1) { $targetSection = $makeSection($label); }
                    } elseif (str_starts_with($name,'EnableQuality') || str_starts_with($name,'EnableRaw') ||
                        in_array($name, ['MaxRawChecksPerStep','MinRawCoveragePercent'], true)) {
                        $targetSection = -1;
                        foreach ($sections as $index => $existing) {
                            if ($existing['title'] === 'Plausibilitätsprüfung') { $targetSection = $index; break; }
                        }
                        if ($targetSection === -1) { $targetSection = $makeSection('Plausibilitätsprüfung'); }
                    } elseif (str_starts_with($name, 'HeatCycle') || $name === 'AutoContinueHeatCycles') {
                        $targetSection = -1;
                        foreach ($sections as $index => $existing) {
                            if ($existing['title'] === 'Wärmepumpen-Zyklenanalyse') { $targetSection = $index; break; }
                        }
                        if ($targetSection === -1) { $targetSection = $makeSection('Wärmepumpen-Zyklenanalyse'); }
                    } elseif (str_starts_with($name, 'Appliance') || str_starts_with($name, 'AutoContinueAppliances') ||
                        in_array($name, ['WasherStartW','DryerStartW'], true)) {
                        $targetSection = -1;
                        foreach ($sections as $index => $existing) {
                            if ($existing['title'] === 'Geräte- und Programmerkennung') { $targetSection = $index; break; }
                        }
                        if ($targetSection === -1) { $targetSection = $makeSection('Geräte- und Programmerkennung'); }
                    }
                }
                $field = [
                    'name' => $name,
                    'caption' => (string)($node['caption'] ?? $name),
                    'type' => match ($type) {
                        'SelectVariable' => 'variable',
                        'SelectInstance' => 'instance',
                        'NumberSpinner' => 'number',
                        'CheckBox' => 'boolean',
                        'ValidationTextBox', 'PasswordTextBox' => 'text',
                        'Select' => 'select',
                        'List' => 'list',
                        default => 'text'
                    }
                ];
                foreach (['minimum','maximum','digits','options','validVariableTypes','columns','add','delete'] as $key) {
                    if (array_key_exists($key, $node)) { $field[$key] = $node[$key]; }
                }
                $sections[$targetSection]['fields'][] = $field;
            }
        };
        $walk($form['elements'] ?? [], $defaultSection);
        return array_values(array_filter($sections, static fn(array $s): bool => $s['fields'] !== []));
    }

    public static function buildState(string $kind, int $instanceId, string $form, array $dashboard): array
    {
        $configJson = IPS_GetConfiguration($instanceId);
        $config = json_decode($configJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($config)) { $config = []; }
        $sections = self::fieldsFromForm($form, $kind);
        // Do not leak properties not exposed in the authoritative configuration form.
        $allow = [];
        foreach ($sections as $section) {
            foreach ($section['fields'] as $field) { $allow[$field['name']] = true; }
        }
        $config = array_intersect_key($config, $allow);
        foreach ($sections as &$section) {
            foreach ($section['fields'] as &$field) {
                if (array_key_exists($field['name'], $config)) {
                    $field['value'] = $config[$field['name']];
                }
            }
            unset($field);
        }
        unset($section);
        return [
            'kind' => $kind,
            'instanceId' => $instanceId,
            'revision' => hash('sha256', $configJson),
            'sections' => $sections,
            'overview' => $dashboard,
            'updatedAt' => time()
        ];
    }

    public static function parseRequest(mixed $value): array
    {
        if (!is_string($value) || strlen($value) > self::MAX_REQUEST_BYTES) {
            throw new InvalidArgumentException('Ungültige UI-Anfrage');
        }
        $data = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_string($data['action'] ?? null)) {
            throw new InvalidArgumentException('UI-Aktion fehlt');
        }
        return $data;
    }

    /** Correlates broadcast SDK replies to the browser that initiated the action. */
    public static function requestId(array $request): string
    {
        $id = $request['requestId'] ?? '';
        if (!is_string($id) || strlen($id) > 60 || !preg_match('/^[A-Za-z0-9._-]{1,60}$/D', $id)) {
            throw new InvalidArgumentException('Ungültige Dashboard-Anfragekennung');
        }
        return $id;
    }

    /** Only settings present in the Symcon instance form are writable. */
    public static function saveConfiguration(int $instanceId, string $kind, string $form, array $request): array
    {
        $oldJson = IPS_GetConfiguration($instanceId);
        if (($request['revision'] ?? '') !== hash('sha256', $oldJson)) {
            throw new RuntimeException('Die Konfiguration wurde zwischenzeitlich geändert. Bitte aktualisieren und erneut speichern.');
        }
        if (function_exists('IPS_HasChanges') && IPS_HasChanges($instanceId)) {
            throw new RuntimeException('Es gibt bereits ungespeicherte Änderungen in der Instanzkonfiguration. Bitte diese zuerst übernehmen oder verwerfen.');
        }
        $previous = json_decode($oldJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($previous)) { throw new RuntimeException('Konfiguration nicht lesbar'); }
        $inputs = $request['changes'] ?? null;
        if (!is_array($inputs) || count($inputs) > 150) {
            throw new InvalidArgumentException('Ungültige Einstellungsliste');
        }
        $fields = [];
        foreach (self::fieldsFromForm($form, $kind) as $section) {
            foreach ($section['fields'] as $field) { $fields[$field['name']] = $field; }
        }
        $changed = [];
        foreach ($inputs as $name => $incoming) {
            if (!is_string($name) || !isset($fields[$name]) || !array_key_exists($name, $previous)) {
                throw new InvalidArgumentException('Unbekannte Einstellung: ' . (string)$name);
            }
            $before = $previous[$name];
            $after = self::normalizeValue($incoming, $before, $fields[$name]);
            if ($before !== $after) { $changed[$name] = $after; }
        }
        if ($kind === 'analyzer' && $changed !== []) {
            // Avoid storing IDs twice for the same measurement role. The archive engine
            // could otherwise ambiguously merge old and new sources after an update.
            $proposed = array_replace($previous, $changed);
            $additional = json_decode((string)($proposed['AdditionalArchivedSources'] ?? '[]'), true);
            if (!is_array($additional)) { throw new InvalidArgumentException('Ungültige Zusatzquellen'); }
            $used = [];
            $perRole = [];
            foreach ($additional as $entry) {
                $role = (string)($entry['role'] ?? '');
                $id = (int)($entry['variableId'] ?? 0);
                $key = $role . ':' . $id;
                $primaryId = (int)($proposed[$role . 'Variable'] ?? 0);
                if ($id <= 0 || isset($used[$key]) || $id === $primaryId) {
                    throw new InvalidArgumentException('Doppelte oder ungültige Archiv-ID in ' . $role);
                }
                $used[$key] = true;
                $perRole[$role] = ($perRole[$role] ?? 0) + 1;
                if ($perRole[$role] > 8) { throw new InvalidArgumentException('Mehr als 8 Zusatz-IDs für ' . $role); }
            }
        }
        // Performance and timer settings do not change statistics already
        // learned. Never tell the user to reset years of archive progress just
        // because the next chunk size or the timer interval was adjusted.
        $scheduleOnly = [
            'ChunkDays','UpdateMinutes','ThermalChunkDays','ThermalUpdateMinutes',
            'ApplianceChunkHours','ApplianceUpdateMinutes','ApplianceRawCapPerStep',
            'HeatCycleChunkHours','HeatCycleRawCapPerStep','HeatCycleUpdateMinutes',
            'AutoContinue','AutoContinueThermal','AutoContinueAppliances',
            'AutoContinueHeatCycles','ArchiveProgressLogging'
        ];
        $resetRelevant = $kind === 'analyzer' && count(array_diff(array_keys($changed), $scheduleOnly)) > 0;
        $heatCycleOnly = $resetRelevant && count(array_filter(array_keys($changed),
            static fn(string $name): bool => !(str_starts_with($name,'HeatCycle')
                || str_starts_with($name,'HeatPumpHours')
                || in_array($name,$scheduleOnly,true)))) === 0;
        foreach ($changed as $name => $after) { IPS_SetProperty($instanceId, $name, $after); }
        if ($changed !== []) { IPS_ApplyChanges($instanceId); }
        return [
            'status' => 'ok', 'changed' => array_keys($changed),
            'needsReset' => $resetRelevant,
            'note' => !$resetRelevant && $kind === 'analyzer'
                ? 'Analyse-Intervalle, Schrittgroessen oder automatische Fortsetzung aktualisiert. KEIN Analyse-Reset erforderlich.'
                : ($heatCycleOnly
                    ? 'Nur die neue 5-Minuten-Heizzyklusanalyse bei der naechsten Auswertung zuruecksetzen. Hauptanalyse und Heizungs-Stundenkontext behalten.'
                    : ($resetRelevant
                        ? 'Bei geaenderten Archivquellen, Analysezeitraeumen oder Modellregeln die BETROFFENE Analyse bewusst zuruecksetzen.'
                        : 'Einstellungen gespeichert. Bei geaenderten Prognosequellen bitte neu berechnen.'))
        ];
    }

    private static function normalizeValue(mixed $incoming, mixed $before, array $field): mixed
    {
        $type = $field['type'];
        if ($type === 'list') {
            $entries = $incoming;
            if (is_string($entries)) { $entries = json_decode($entries, true, 512, JSON_THROW_ON_ERROR); }
            if (!is_array($entries) || !array_is_list($entries) || count($entries) > self::MAX_CONFIG_ROWS) {
                throw new InvalidArgumentException('Zusatzquellen/Grenzwerte: ungültige Zeilen');
            }
            $allowedColumns = [];
            foreach ($field['columns'] ?? [] as $column) { $allowedColumns[$column['name']] = $column; }
            $rows = [];
            foreach ($entries as $entry) {
                if (!is_array($entry)) { throw new InvalidArgumentException('Ungültige Listenzeile'); }
                $row = [];
                foreach ($allowedColumns as $columnName => $column) {
                    $v = $entry[$columnName] ?? ($column['add'] ?? '');
                    $edit = $column['edit'] ?? ['type' => 'ValidationTextBox'];
                    $colField = ['type' => match ((string)($edit['type'] ?? '')) {
                        'SelectVariable' => 'variable', 'NumberSpinner' => 'number',
                        'Select' => 'select', default => 'text'
                    }] + $edit;
                    $row[$columnName] = self::normalizeScalar($v, $column['add'] ?? '', $colField);
                }
                if (!in_array($row['role'] ?? '', array_column($allowedColumns['role']['edit']['options'] ?? [], 'value'), true)) {
                    throw new InvalidArgumentException('Unbekannte Messgröße in Listenzeile');
                }
                if (($field['name'] ?? '') === 'AdditionalArchivedSources') {
                    if ((int)($row['variableId'] ?? 0) <= 0) { throw new InvalidArgumentException('Archiv-ID in Zusatzquelle fehlt'); }
                    foreach (['fromDate','toDate'] as $dateField) {
                        $date = (string)($row[$dateField] ?? '');
                        if ($date !== '' && !self::validIsoDate($date)) {
                            throw new InvalidArgumentException('Datum muss JJJJ-MM-TT sein');
                        }
                    }
                    if ($row['fromDate'] !== '' && $row['toDate'] !== '' && $row['fromDate'] > $row['toDate']) {
                        throw new InvalidArgumentException('Von-Datum liegt nach Bis-Datum');
                    }
                    if ((float)$row['scale'] == 0.0) { throw new InvalidArgumentException('Skalierung 0 ist ungültig'); }
                }
                if (($field['name'] ?? '') === 'PlausibilityOverrides' && (float)$row['min'] >= (float)$row['max']) {
                    throw new InvalidArgumentException('Plausibilität: Minimum muss kleiner als Maximum sein');
                }
                $rows[] = $row;
            }
            return json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        return self::normalizeScalar($incoming, $before, $field);
    }

    private static function normalizeScalar(mixed $incoming, mixed $before, array $field): mixed
    {
        $kind = $field['type'] ?? 'text';
        if ($kind === 'boolean') {
            if (!is_bool($incoming)) { throw new InvalidArgumentException('Schalter muss true/false sein'); }
            return $incoming;
        }
        if ($kind === 'variable' || $kind === 'instance') {
            if (!is_numeric($incoming) || (int)$incoming != (float)$incoming || (float)$incoming < 0 || (float)$incoming > PHP_INT_MAX) {
                throw new InvalidArgumentException('Objekt-ID muss eine positive ganze Zahl sein');
            }
            $id = (int)$incoming;
            if ($id > 0) {
                if ($kind === 'variable' && !IPS_VariableExists($id)) { throw new InvalidArgumentException('Symcon-Variable #' . $id . ' nicht vorhanden'); }
                if ($kind === 'instance' && !IPS_InstanceExists($id)) { throw new InvalidArgumentException('Symcon-Instanz #' . $id . ' nicht vorhanden'); }
                if ($kind === 'variable' && isset($field['validVariableTypes'])) {
                    $vt = (int)(IPS_GetVariable($id)['VariableType'] ?? -1);
                    if (!in_array($vt, $field['validVariableTypes'], true)) {
                        throw new InvalidArgumentException('Variable #' . $id . ' hat einen unpassenden Datentyp');
                    }
                }
            }
            return $id;
        }
        if ($kind === 'select' && isset($field['options']) && !is_numeric($incoming)) {
            $choices = array_column($field['options'], 'value');
            if (!is_string($incoming) || !in_array($incoming, $choices, true)) {
                throw new InvalidArgumentException('Unbekannte Auswahl');
            }
            return $incoming;
        }
        if ($kind === 'number' || $kind === 'select') {
            if (!is_numeric($incoming)) { throw new InvalidArgumentException('Zahlenfeld enthält keinen Zahlenwert'); }
            $v = (float)$incoming;
            if (!is_finite($v) || abs($v) > 1e10) { throw new InvalidArgumentException('Zahlenwert außerhalb des gültigen Bereichs'); }
            if (isset($field['minimum']) && $v < (float)$field['minimum']) { throw new InvalidArgumentException('Wert unter Minimum'); }
            if (isset($field['maximum']) && $v > (float)$field['maximum']) { throw new InvalidArgumentException('Wert über Maximum'); }
            if ($kind === 'select' && isset($field['options'])) {
                $choices = array_column($field['options'], 'value');
                if (!in_array((int)$v, $choices, true) && !in_array($v, $choices, true)) {
                    throw new InvalidArgumentException('Unbekannte Auswahl');
                }
            }
            if (is_int($before) && (int)($field['digits'] ?? 0) <= 0) {
                if ($v !== (float)(int)$v) { throw new InvalidArgumentException('Dieses Feld erfordert eine ganze Zahl'); }
                return (int)$v;
            }
            if (is_float($before) || (int)($field['digits'] ?? 0) > 0) { return $v; }
            return is_string($before) ? (string)$incoming : (int)$v;
        }
        if ($kind === 'text') {
            if (!is_string($incoming) || strlen($incoming) > 2000) {
                throw new InvalidArgumentException('Text ist zu lang oder ungültig');
            }
            return $incoming;
        }
        throw new InvalidArgumentException('Unbekannter Feldtyp');
    }

    private static function validIsoDate(string $s): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m)) { return false; }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /** Search is user-initiated, capped, and never modifies a Symcon object. */
    public static function searchObjects(string $kind, string $form, array $request): array
    {
        $fieldName = (string)($request['field'] ?? '');
        $query = trim((string)($request['query'] ?? ''));
        if (strlen($query) < 2 || strlen($query) > 70) { throw new InvalidArgumentException('Mindestens 2 Zeichen eingeben'); }
        $fields = [];
        foreach (self::fieldsFromForm($form, $kind) as $s) { foreach ($s['fields'] as $f) { $fields[$f['name']] = $f; } }
        if (!isset($fields[$fieldName])) { throw new InvalidArgumentException('Unbekanntes Suchfeld'); }
        $f = $fields[$fieldName];
        if ($f['type'] !== 'variable' && $f['type'] !== 'instance' && $f['type'] !== 'list') {
            throw new InvalidArgumentException('Keine Objektauswahl');
        }
        $instance = $f['type'] === 'instance';
        $possibleTypes = $f['validVariableTypes'] ?? [0,1,2,3];
        if ($f['type'] === 'list') { $possibleTypes = [1,2]; }
        $ids = $instance ? IPS_GetInstanceList() : IPS_GetVariableList();
        $q = self::lower($query);
        $matches = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if (count($matches) >= 45) { break; }
            if (!$instance) {
                $meta = IPS_GetVariable($id);
                if (!in_array((int)$meta['VariableType'], $possibleTypes, true)) { continue; }
            }
            $path = self::objectPath($id);
            if (!str_contains(self::lower($path), $q) && !str_contains((string)$id, $query)) { continue; }
            $matches[] = ['id'=>$id, 'path'=>$path, 'name'=>IPS_GetName($id)];
        }
        return ['status'=>'ok', 'matches'=>$matches, 'limited'=>count($matches)>=45, 'query'=>$query, 'field'=>$fieldName];
    }

    public static function objectPath(int $id): string
    {
        if ($id <= 0) { return 'Nicht ausgewählt'; }
        $parts=[];
        $seen=[];
        for ($i=0; $i<9 && $id>0; $i++) {
            if (isset($seen[$id])) { break; }
            $seen[$id]=true;
            try {
                $parts[] = IPS_GetName($id);
                $info = IPS_GetObject($id);
            } catch (Throwable $e) { break; }
            $id = (int)($info['ParentID'] ?? 0);
        }
        return implode(' / ', array_reverse($parts));
    }

    private static function lower(string $text): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
    }
}
