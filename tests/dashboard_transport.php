<?php

declare(strict_types=1);

// Stand-alone HTML SDK transport contract: two modules, no live IP-Symcon service.
class IPSModuleStrict
{
    public int $InstanceID = 7722;
    protected array $p = [], $buffers = [];
    public array $messages = [], $debugs = [];
    public function Create(): void {} public function ApplyChanges(): void {}
    protected function RegisterPropertyInteger(string $n, int $v): void { $this->p[$n] = $v; }
    protected function RegisterPropertyFloat(string $n, float $v): void { $this->p[$n] = $v; }
    protected function RegisterPropertyString(string $n, string $v): void { $this->p[$n] = $v; }
    protected function RegisterPropertyBoolean(string $n, bool $v): void { $this->p[$n] = $v; }
    protected function ReadPropertyInteger(string $n): int { return $this->p[$n]; }
    protected function ReadPropertyFloat(string $n): float { return $this->p[$n]; }
    protected function ReadPropertyString(string $n): string { return $this->p[$n]; }
    protected function ReadPropertyBoolean(string $n): bool { return $this->p[$n]; }
    protected function RegisterTimer(string $name, int $interval, string $script): void {}
    protected function RegisterVariableString(string $id, string $caption, string $profile, int $position): void {}
    protected function SetBuffer(string $name, string $value): void { $this->buffers[$name] = $value; }
    protected function GetBuffer(string $name): string { return $this->buffers[$name] ?? ''; }
    protected function SetValue(string $name, mixed $value): void {}
    protected function SendDebug(string $tag, string $message, int $format): void { $this->debugs[] = [$tag,$message]; }
    protected function UpdateVisualizationValue(mixed $value): bool { $this->messages[] = $value; return true; }
    public function configuration(): array { return $this->p; }

    protected function RegisterVariableInteger(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterVariableFloat(string $ident, string $label, mixed $profile = '', int $pos = 0): void {}
    protected function RegisterAttributeString(string $ident, string $default): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ??= $default;}
    protected function ReadAttributeString(string $ident): string {return (string)($GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ?? '');}
    protected function WriteAttributeString(string $ident, string $value): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] = $value;}
    protected function RegisterAttributeInteger(string $ident, int $default): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ??= $default;}
    protected function ReadAttributeInteger(string $ident): int {return (int)($GLOBALS['__sem_attributes'][$this->InstanceID][$ident] ?? 0);}
    protected function WriteAttributeInteger(string $ident, int $value): void {$GLOBALS['__sem_attributes'][$this->InstanceID][$ident] = $value;}
    protected function GetValue(string $ident): mixed {return $GLOBALS['__sem_var_store'][$this->InstanceID][$ident] ?? '';}
    protected function GetIDForIdent(string $ident): int {return crc32($ident) % 45000 + 10000;}
}
function IPS_GetConfiguration(int $id): string { return json_encode($GLOBALS['active']->configuration(), JSON_THROW_ON_ERROR); }
function IPS_HasChanges(int $id): bool { return false; }
function IPS_GetObject(int $id): array { return ['ParentID' => 0]; }
function IPS_GetName(int $id): string { return 'Variable ' . $id; }
function IPS_GetInstanceList(): array { return []; }
function IPS_GetVariableList(): array { return []; }
function IPS_VariableExists(int $id): bool { return false; }
function IPS_InstanceExists(int $id): bool { return false; }
require __DIR__ . '/../EnergyManager/module.php';
require __DIR__ . '/../EnergyAnalyzer/module.php';

foreach ([new EnergyManager(), new EnergyAnalyzer()] as $m) {
    $GLOBALS['active'] = $m;
    $m->Create();
    $m->RequestAction('SEM_Dashboard', json_encode(['action'=>'ping', 'requestId'=>'test-1'], JSON_THROW_ON_ERROR));
    $reply = json_decode(end($m->messages), true, 512, JSON_THROW_ON_ERROR);
    assert($reply['action'] === 'ping');
    assert($reply['requestId'] === 'test-1');
    assert($reply['type'] === 'overview');
    assert($reply['response']['status'] === 'ok');
    assert(isset($reply['overview']));

    $m->RequestAction('SEM_Dashboard', json_encode(['action'=>'refresh', 'requestId'=>'test-2'], JSON_THROW_ON_ERROR));
    $reply = json_decode(end($m->messages), true, 512, JSON_THROW_ON_ERROR);
    assert($reply['type'] === 'overview' && isset($reply['overview']));
    assert(!isset($reply['state'])); // low-cost auto-refresh

    $m->RequestAction('SEM_Dashboard', json_encode(['action'=>'refresh', 'full'=>true, 'requestId'=>'test-3'], JSON_THROW_ON_ERROR));
    $reply = json_decode(end($m->messages), true, 512, JSON_THROW_ON_ERROR);
    assert($reply['type'] === 'state' && count($reply['state']['sections']) > 0);

    $m->RequestAction('SEM_Dashboard', json_encode(['action'=>'unknownAction', 'requestId'=>'test-4'], JSON_THROW_ON_ERROR));
    $reply = json_decode(end($m->messages), true, 512, JSON_THROW_ON_ERROR);
    assert($reply['type'] === 'error');
    assert($reply['requestId'] === 'test-4');
    assert(str_contains($reply['message'], 'Nicht zugelassener Befehl'));
    assert(str_contains($reply['details']['location'], 'module.php'));
    assert($reply['details']['exception'] === 'InvalidArgumentException');
    assert(count($m->debugs) >= 1);

    // Any further valid action clears the recorded error on the server.
    $m->RequestAction('SEM_Dashboard', json_encode(['action'=>'ping', 'requestId'=>'test-5'], JSON_THROW_ON_ERROR));
    $reply = json_decode(end($m->messages), true, 512, JSON_THROW_ON_ERROR);
    assert($reply['type'] === 'overview');
    assert(empty($reply['overview']['uiLastError']));
}
echo "PASS: SDK reply correlation, low-cost refresh, full config refresh, backend error details in both modules\n";
