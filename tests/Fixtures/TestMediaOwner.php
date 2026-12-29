<?php

namespace YSiteKit\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use YSiteKit\Media\HasMedia;

class TestMediaOwner extends Model
{
    use HasMedia;

    protected $table = 'media_owners';

    protected $guarded = [];
}
