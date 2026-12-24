<?php

declare(strict_types=1);

/*
 * Only the names: the messages themselves are Laravel's own. These are what the
 * admin forms call a field, so an error reads "The Malayalam name field is
 * required" rather than "The name.ml field is required".
 */
return [
    'attributes' => [
        'name.ml' => 'Malayalam name',
        'name.en' => 'English name',
        'title.ml' => 'Malayalam title',
        'title.en' => 'English title',
        'description.ml' => 'Malayalam description',
        'description.en' => 'English description',
        'name_ml' => 'Malayalam name',
        'name_en' => 'English name',
        'xp_required' => 'XP required',
        'icon_image' => 'image',
        'amount_rupees' => 'price',
        'base_amount_rupees' => 'was price',
        'criteria_type' => 'requirement',
        'criteria_value' => 'target number',
    ],
];
