<?php

namespace App\Enums;

/**
 * Máquina de estados do imóvel (escopo Fase 1, seção 5.1).
 * Só `available` aparece no site e nos portais.
 */
enum PropertyStatus: string
{
    case Draft = 'draft';
    case Available = 'available';
    case Reserved = 'reserved';
    case Sold = 'sold';
    case Rented = 'rented';
    case Suspended = 'suspended';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Rascunho',
            self::Available => 'Disponível',
            self::Reserved => 'Reservado',
            self::Sold => 'Vendido',
            self::Rented => 'Alugado',
            self::Suspended => 'Suspenso',
            self::Archived => 'Arquivado',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Available => 'success',
            self::Reserved => 'warning',
            self::Sold, self::Rented => 'info',
            self::Suspended => 'danger',
            default => 'dark',
        };
    }

    /**
     * Transições permitidas por ação.
     *
     * @return array<string, array{from: list<self>, to: self, label: string}>
     */
    public static function transitions(): array
    {
        return [
            'publish' => ['from' => [self::Draft], 'to' => self::Available, 'label' => 'Publicar'],
            'unpublish' => ['from' => [self::Available], 'to' => self::Draft, 'label' => 'Voltar para rascunho'],
            'reserve' => ['from' => [self::Available], 'to' => self::Reserved, 'label' => 'Reservar'],
            'release' => ['from' => [self::Reserved], 'to' => self::Available, 'label' => 'Liberar reserva'],
            'sell' => ['from' => [self::Available, self::Reserved], 'to' => self::Sold, 'label' => 'Marcar vendido'],
            'rent' => ['from' => [self::Available, self::Reserved], 'to' => self::Rented, 'label' => 'Marcar alugado'],
            'suspend' => ['from' => [self::Available, self::Reserved], 'to' => self::Suspended, 'label' => 'Suspender'],
            'reactivate' => ['from' => [self::Suspended], 'to' => self::Available, 'label' => 'Reativar'],
            'archive' => ['from' => [self::Draft, self::Available, self::Reserved, self::Sold, self::Rented, self::Suspended], 'to' => self::Archived, 'label' => 'Arquivar'],
        ];
    }

    /** Ações restritas a dono e gestor. */
    public static function managerOnlyActions(): array
    {
        return ['archive'];
    }

    /** @return list<string> ações possíveis a partir deste estado */
    public function availableActions(): array
    {
        return array_keys(array_filter(
            self::transitions(),
            fn (array $t) => in_array($this, $t['from'], true),
        ));
    }
}
