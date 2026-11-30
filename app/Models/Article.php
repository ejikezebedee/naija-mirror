<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
class Article extends Model {
 protected $fillable=['category_id','user_id','title','slug','excerpt','body','sources','correction','kind','status','seo_title','seo_description','illustration','featured','indexable','publish_at','content_updated_at','revision'];
 protected function casts(): array {return ['revision'=>'integer','featured'=>'boolean','indexable'=>'boolean','publish_at'=>'datetime','content_updated_at'=>'datetime'];}
 public function category(){return $this->belongsTo(Category::class);}
 public function author(){return $this->belongsTo(User::class,'user_id');}
 public function scopeVisible(Builder $q): Builder {return $q->whereIn('status',['published','scheduled'])->whereNotNull('publish_at')->where('publish_at','<=',now());}
 public function scopeIndexable(Builder $q): Builder {return $q->visible()->where('indexable',true);}
 public function isVisible(): bool {return in_array($this->status,['published','scheduled'],true)&&$this->publish_at!==null&&$this->publish_at->lte(now());}
 public function readingMinutes(): int {return max(1,(int)ceil(str_word_count($this->body)/220));}
 public function url(): string {return route('article',$this->slug);}
 public function imageUrl(): ?string {return in_array($this->illustration,['governance','city','innovation','education'],true)?asset('assets/'.$this->illustration.'.svg'):null;}
 public function paragraphs(): array {return preg_split('/\R\s*\R/u',trim($this->body),-1,PREG_SPLIT_NO_EMPTY)?:[];}
}
