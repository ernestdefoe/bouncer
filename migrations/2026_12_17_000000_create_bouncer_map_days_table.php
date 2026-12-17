<?php

/*
 * This file is part of ernestdefoe/bouncer.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

// The map's requests per day, by country and kind. No addresses.
return Migration::createTable('bouncer_map_days', function (Blueprint $table) {
    $table->date('day');
    $table->char('country', 2);
    $table->char('class', 1);
    $table->unsignedInteger('hits')->default(0);
    $table->primary(['day', 'country', 'class']);
});
