<?php

namespace YSiteKit\Access;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One permission, named in the site's permission config (`permissions`) -
 * `access:sync` keeps the table equal to that list. The site's
 * App\Models\Permission extends it.
 *
 * @property int $id
 * @property string $name
 */
class Permission extends Model
{
    protected $table = 'permissions';

    protected $fillable = ['name'];

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Access::roleModel(), 'role_permissions', 'permission_id', 'role_id');
    }
}
