<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BranchLabelSetting extends Model
{
    public const DEFAULT_WIDTH = 42;

    public const DEFAULT_HEIGHT = 30;

    public const DEFAULT_SIZE = self::DEFAULT_WIDTH.'x'.self::DEFAULT_HEIGHT;

    protected $attributes = [
        'default_template' => 'name_price_barcode',
        'default_size' => self::DEFAULT_SIZE,
        'default_print_mode' => 'a4',
        'custom_width' => self::DEFAULT_WIDTH,
        'custom_height' => self::DEFAULT_HEIGHT,
    ];

    protected $fillable = [
        'company_id', 'branch_id', 'print_destinations', 'default_template',
        'default_size', 'custom_heading',
        'default_print_mode', 'use_custom_size', 'custom_width', 'custom_height',
    ];

    protected $casts = [
        'print_destinations' => 'array',
        'use_custom_size' => 'boolean',
        'custom_width' => 'integer',
        'custom_height' => 'integer',
    ];
}
