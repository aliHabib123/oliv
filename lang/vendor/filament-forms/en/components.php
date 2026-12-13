<?php

// Overrides for Filament's form strings. Laravel merges this over the package
// file, so only the keys listed here change. The Builder is where clients add
// sections to their home screen, so it says "section", not "block".
return [

    'builder' => [

        'actions' => [

            'add_between' => [
                'label' => 'Insert between sections',
            ],

            'edit' => [
                'modal' => [
                    'heading' => 'Edit section',
                ],
            ],

        ],

    ],

];
