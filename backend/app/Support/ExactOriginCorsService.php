<?php

namespace App\Support;

use Fruitcake\Cors\CorsService;

class ExactOriginCorsService extends CorsService
{
    public function setOptions(array $options): void
    {
        // Exact patterns keep Fruitcake on its request-dependent path even
        // when only one origin is configured, including on cached responses.
        $options['allowed_origins_patterns'] = array_map(
            fn (string $origin): string => '#\A'.preg_quote($origin, '#').'\z#',
            $options['allowed_origins'] ?? [],
        );
        $options['allowed_origins'] = [];

        parent::setOptions($options);
    }
}
