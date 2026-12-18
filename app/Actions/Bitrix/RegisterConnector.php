<?php

namespace App\Actions\Bitrix;

use App\Clients\BitrixClient;
use App\Exceptions\BitrixApiException;
use App\Models\Portal;

/**
 * Registers the open-line connector in a portal and subscribes to its events.
 */
class RegisterConnector
{
    /**
     * Portal events the connector listens to.
     *
     * @var list<string>
     */
    public const array EVENTS = [
        'ONIMCONNECTORMESSAGEADD',
        'ONIMCONNECTORSTATUSDELETE',
        'ONIMCONNECTORLINEDELETE',
        'ONAPPUNINSTALL',
    ];

    /**
     * @throws BitrixApiException
     */
    public function handle(Portal $portal): void
    {
        $client = BitrixClient::for($portal);

        $client->registerConnector([
            'ID' => config('connector.bitrix.connector.id'),
            'NAME' => config('connector.bitrix.connector.name'),
            'ICON' => [
                'DATA_IMAGE' => $this->icon('#FFFFFF'),
                'COLOR' => '#B5338A',
                'SIZE' => '90%',
                'POSITION' => 'center',
            ],
            'ICON_DISABLED' => [
                'DATA_IMAGE' => $this->icon('#FFFFFF'),
                'COLOR' => '#A8ADB4',
                'SIZE' => '90%',
                'POSITION' => 'center',
            ],
            'PLACEMENT_HANDLER' => route('bitrix.settings.show'),
            'NEED_SIGNATURE' => false,
        ]);

        foreach (self::EVENTS as $event) {
            $client->bindEvent($event, route('bitrix.events'));
        }

        $portal->update(['connector_registered_at' => now()]);
    }

    /**
     * Connector tile icon as an SVG data URI.
     */
    private function icon(string $color): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 70 70" fill="none" stroke="'.$color.'" stroke-width="4">'
            .'<rect x="17" y="17" width="36" height="36" rx="10"/>'
            .'<circle cx="35" cy="35" r="8.5"/>'
            .'<circle cx="45.5" cy="24.5" r="1.5" fill="'.$color.'"/>'
            .'</svg>';

        return 'data:image/svg+xml;charset=US-ASCII,'.rawurlencode($svg);
    }
}
