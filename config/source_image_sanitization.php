<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Branding regions from external source sites
    |--------------------------------------------------------------------------
    |
    | These rules are intentionally opt-in. A region is altered only when the
    | image is attributable to the matching source domain, which protects manual
    | uploads and unbranded editorial images. Coordinates are percentages of the
    | original image and are processed locally with GD (no AI request or tokens).
    |
    */
    'domains' => [
        'quintanaroohoy.com' => [
            // Opaque cover: remove the mark altogether instead of merely blurring it.
            ['x' => 0.73, 'y' => 0.0, 'width' => 0.27, 'height' => 0.28, 'mode' => 'cover'],
        ],
    ],
];
