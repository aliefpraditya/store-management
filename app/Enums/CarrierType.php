<?php

namespace App\Enums;

/**
 * How a carrier brings the goods: by container (shipped, so the container number and the vessel matter) or over land (a truck,
 * where the plate number is what identifies the load and there is no vessel). The type only decides the words and the fields on
 * the shipment screens; the flow of a shipment is the same for both.
 */
enum CarrierType: string
{
    case Container = 'container';
    case Land = 'land';

    public function label(): string
    {
        return match ($this) {
            self::Container => 'Kontainer',
            self::Land => 'Darat',
        };
    }

    /** What one load of this carrier is called, e.g. "Container" or "Truk". */
    public function loadName(): string
    {
        return match ($this) {
            self::Container => 'Container',
            self::Land => 'Truk',
        };
    }

    /** The label of the number that identifies a load. */
    public function loadNumberLabel(): string
    {
        return match ($this) {
            self::Container => 'No. container',
            self::Land => 'No. polisi',
        };
    }

    public function hasVessel(): bool
    {
        return $this === self::Container;
    }

    /**
     * What the screens need to word themselves for this type.
     *
     * @return array{value: string, label: string, load_name: string, load_number_label: string, has_vessel: bool}
     */
    public function payload(): array
    {
        return [
            'value' => $this->value,
            'label' => $this->label(),
            'load_name' => $this->loadName(),
            'load_number_label' => $this->loadNumberLabel(),
            'has_vessel' => $this->hasVessel(),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $type): array => ['value' => $type->value, 'label' => $type->label()], self::cases());
    }
}
