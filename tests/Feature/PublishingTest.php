<?php
namespace Tests\Feature;
use App\Models\{Article,Category,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class PublishingTest extends TestCase {
 use RefreshDatabase;
 private function owner(){return User::create(['name'=>'Editor','email'=>'editor@example.invalid','password'=>'a-long-test-password','role'=>'owner']);}
 private function category(){return Category::create(['name'=>'Politics','slug'=>'politics','description'=>'Political reporting']);}
 private function article($user,$category,array $extra=[]){return Article::create(array_merge(['user_id'=>$user->id,'category_id'=>$category->id,'title'=>'Example article','slug'=>'example','excerpt'=>'Summary','body'=>'Body text','status'=>'draft','kind'=>'news','publish_at'=>now(),'indexable'=>true],$extra));}
 public function test_guest_cannot_access_newsroom_or_drafts():void{$a=$this->article($this->owner(),$this->category());$this->get('/admin')->assertRedirect('/login');$this->get($a->url())->assertNotFound();$this->get('/admin/articles/'.$a->id.'/preview')->assertRedirect('/login');}
 public function test_reader_cannot_edit():void{$u=$this->owner();$u->update(['role'=>'reader']);$this->actingAs($u)->get('/admin')->assertForbidden();}
 public function test_scheduled_article_visibility_and_request_counts():void{$a=$this->article($this->owner(),$this->category(),['status'=>'scheduled','publish_at'=>now()->addHour()]);$this->get($a->url())->assertNotFound();$this->travel(2)->hours();$this->get($a->url())->assertOk()->assertSee('Example article');$this->assertDatabaseHas('article_views',['article_id'=>$a->id,'views'=>1]);}
 public function test_indexable_sitemap_excludes_drafts_and_noindex():void{config(['site.indexable'=>true]);$u=$this->owner();$c=$this->category();$this->article($u,$c,['status'=>'published','slug'=>'public-story']);$this->article($u,$c,['slug'=>'draft-story']);$this->article($u,$c,['status'=>'published','indexable'=>false,'slug'=>'private-index']);$this->get('/sitemap.xml')->assertOk()->assertSee('public-story')->assertDontSee('draft-story')->assertDontSee('private-index');}
 public function test_development_robots_blocks_indexing():void{$this->get('/robots.txt')->assertOk()->assertSee('Disallow: /');}
 public function test_staff_write_audit_and_revision_and_conflict():void{$u=$this->owner();$c=$this->category();$d=['title'=>'New headline','excerpt'=>'Excerpt','body'=>'Body text','category_id'=>$c->id,'status'=>'draft','kind'=>'analysis','indexable'=>1];$this->actingAs($u)->post('/admin/articles',$d)->assertRedirect();$a=Article::firstOrFail();$this->assertDatabaseCount('audit_logs',1);$this->assertDatabaseCount('article_revisions',1);$this->put('/admin/articles/'.$a->id,$d+['version'=>1])->assertRedirect();$this->assertDatabaseCount('article_revisions',2);$this->put('/admin/articles/'.$a->id,$d+['version'=>1])->assertSessionHasErrors('title');}
 public function test_text_is_escaped():void{$a=$this->article($this->owner(),$this->category(),['status'=>'published','body'=>'<script>alert(1)</script>']);$this->get($a->url())->assertOk()->assertDontSee('<script>alert(1)</script>',false)->assertSee('&lt;script&gt;',false);}
}
