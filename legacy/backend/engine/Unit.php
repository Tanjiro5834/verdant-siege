<?php
require_once __DIR__ . '/../utils/AutoAccessors.php';

class Unit {
    use AutoAccessors;

    private string $id;
    private string $type;
    private int $row;
    private int $col;
    private float $health;
    private float $maxHealth;
    private int $damage;
    private float $attackCooldown;
    private float $currentCooldown = 0;
    private float $range;
    private bool $isAttacking = false;
    
    public function __construct(string $type, int $row, int $col, array $stats) {
        $this->id = uniqid();
        $this->type = $type;
        $this->row = $row;
        $this->col = $col;
        $this->health = $stats['health'];
        $this->maxHealth = $stats['health'];
        $this->damage = $stats['damage'];
        $this->attackCooldown = $stats['cooldown'];
        $this->range = $stats['range'];
    }
    
    public function update(float $deltaTime): void {
        if ($this->currentCooldown > 0) {
            $this->currentCooldown -= $deltaTime;
        }
        $this->isAttacking = false;
    }
    
    public function attack(Unit $target): void {
        if ($this->canAttack()) {
            $target->takeDamage($this->damage);
            $this->currentCooldown = $this->attackCooldown;
            $this->isAttacking = true;
        }
    }
    
    public function takeDamage(int $amount): void {
        $this->health -= $amount;
    }
    
    public function canAttack(): bool {
        return $this->currentCooldown <= 0 && $this->health > 0;
    }
    
    public function resetAttackCooldown(): void {
        $this->currentCooldown = 0;
    }
    
    public function isDead(): bool {
        return $this->health <= 0;
    }
    
    public function getHealthPercent(): float {
        return $this->health / $this->maxHealth;
    }
}