<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    public const ROLE_LABELS = ['admin' => 'Admin', 'ceo' => 'CEO', 'coo' => 'COO', 'cso' => 'CSO', 'hod' => 'HOD', 'staff' => 'Staff', 'partner' => 'Partner'];

    protected $guarded = ['id'];

    protected $hidden = ['password', 'remember_token', 'setup_token_hash'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'password_set_at' => 'datetime',
            'setup_token_expires_at' => 'datetime',
            'reset_requested_at' => 'datetime',
            'last_login_at' => 'datetime',
            'wfh_from' => 'date',
            'partner_access' => 'array',
            'preferences' => 'array',
        ];
    }

    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class)->withPivot('position')->orderBy('department_user.position');
    }

    public function lineManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'line_manager_id');
    }

    public function roleLabel(): string
    {
        return self::ROLE_LABELS[$this->role] ?? 'Staff';
    }

    public function firstName(): string
    {
        return explode(' ', trim($this->name))[0] ?: $this->name;
    }

    /** "[Name] · Department" as shown in approval queues */
    public function whoLine(): string
    {
        $d = $this->departments->first();
        return $this->name.($d ? ' · '.$d->name : '');
    }

    public function initials(): string
    {
        $parts = preg_split('/\s+/', trim($this->name)) ?: [];
        return strtoupper(implode('', array_map(fn ($p) => mb_substr($p, 0, 1), array_slice($parts, 0, 2))));
    }

    /** Address of the staff photo for the page ('' when there is none). The ?v= part changes with each new photo. */
    public function photoUrl(): string
    {
        return $this->photo_path ? '/staff-photos/'.$this->id.'?v='.substr(md5($this->photo_path), 0, 8) : '';
    }

    public function pref(string $key, $default = null)
    {
        return ($this->preferences ?? [])[$key] ?? $default;
    }
}
