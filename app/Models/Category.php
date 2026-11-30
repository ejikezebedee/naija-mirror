<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Category extends Model {
 protected $fillable=['parent_id','name','slug','description','position'];
 public function parent(){return $this->belongsTo(self::class,'parent_id');}
 public function children(){return $this->hasMany(self::class,'parent_id')->orderBy('position');}
 public function articles(){return $this->hasMany(Article::class);}
 public function url(): string {return $this->slug==='politics'?route('politics'):($this->parent?->slug==='politics'?route('politics.topic',$this->slug):route('section',$this->slug));}
}
