<?php

namespace GlpiPlugin\Tecnicomovel;

use Location;

/**
 * Caminho até a localização de um chamado.
 */
final class Place
{
    private const FIELDS = ['address', 'town', 'state', 'postcode', 'country'];

    /**
     * Sala e andar raramente têm endereço próprio: vale o do primeiro nível acima que tiver.
     *
     * @return array{address: string, url: string}|null null se nenhum nível tiver endereço
     */
    public static function directions(int $locations_id): ?array
    {
        $location    = new Location();
        $coordinates = '';
        $address     = [];
        while ($locations_id > 0 && $location->getFromDB($locations_id)) {
            $fields = array_map(static fn($value): string => trim((string) $value), $location->fields);
            if ($address === [] && $coordinates === '') {
                $coordinates = self::coordinates($fields['latitude'], $fields['longitude']);
            }
            // Depois de achar a rua, os níveis acima só completam cidade, estado etc.
            if ($address !== [] || $fields['address'] !== '' || $fields['postcode'] !== '') {
                foreach (self::FIELDS as $field) {
                    $address[$field] = ($address[$field] ?? '') !== '' ? $address[$field] : $fields[$field];
                }
            }
            $locations_id = (int) $fields['locations_id'];
        }

        $text        = implode(', ', preg_replace('/\s*[\r\n]+\s*/', ', ', array_filter($address, static fn(string $v): bool => $v !== '')));
        $destination = $coordinates !== '' ? $coordinates : $text;
        if ($destination === '') {
            return null;
        }
        return [
            'address' => $text,
            // Abre o aplicativo de mapas no celular e o site no computador.
            'url'     => 'https://www.google.com/maps/dir/?' . http_build_query(['api' => 1, 'destination' => $destination]),
        ];
    }

    private static function coordinates(string $latitude, string $longitude): string
    {
        $valid = is_numeric($latitude) && is_numeric($longitude) && abs((float) $latitude) <= 90 && abs((float) $longitude) <= 180;
        return $valid ? "$latitude,$longitude" : '';
    }
}
