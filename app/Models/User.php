<?php
namespace App\Models;
use Illuminate\Foundation\Auth\User as Authenticatable;
class User extends Authenticatable {
 protected $fillable=['name','email','password','role'];
 protected $hidden=['password','remember_token','email'];
 protected function casts(): array { return ['password'=>'hashed']; }
 public function articles(){return $this->hasMany(Article::class);}
 public function canEdit(): bool { return in_array($this->role,['owner','editor'],true); }
}
