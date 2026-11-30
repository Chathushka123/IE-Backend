<?php

namespace App;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;
use App\Support\Concerns\ScopedToFactories;

class User extends Authenticatable implements JWTSubject
{
    use Notifiable;
    use ScopedToFactories;


    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    public static function boot()
    {
       parent::boot();
       static::creating(function($model)
       {
           $user = Auth::user();
           $model->created_by_id = $user->id;
           $model->updated_by_id = $user->id;
       });
       static::updating(function($model)
       {
           $user = Auth::user();
           $model->updated_by_id = $user->id;
       });
   }
    protected $fillable = [
        'name', 
        'email', 
        'password', 
        'role_id',
        'is_active',
        'common_user',
        'common_user_state',
    ];

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
         'remember_token',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    public function bundle_bins()
    {
        return $this->hasMany(BundleBin::class);
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    /** Holds the Admin role, or is the built-in system administrator. */
    public function isAdmin(): bool
    {
        return $this->email === 'sysadmin@gmail.com' || optional($this->role)->role_code === 'Admin';
    }

    public function factories()
    {
        return $this->belongsToMany(Factory::class, 'factory_user');
    }

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [];
    }
}
