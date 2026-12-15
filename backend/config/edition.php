<?php

return [
    'mode' => match (env('RESTOFLOW_EDITION', 'v3')) {
        'lite' => 'lite',
        'v3' => 'v3',
        default => throw new InvalidArgumentException('RESTOFLOW_EDITION must be v3 or lite.'),
    },
];
