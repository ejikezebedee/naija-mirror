<?php
namespace App\Http\Controllers;
use App\Models\{Article,Category};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
class EditorialController {
 public function dashboard(){return view('admin.dashboard',['total'=>Article::count(),'live'=>Article::visible()->count(),'drafts'=>Article::whereIn('status',['draft','review'])->count(),'views'=>DB::table('article_views')->sum('views'),'recent'=>Article::with('category')->latest('updated_at')->limit(8)->get(),'scheduled'=>Article::where('status','scheduled')->where('publish_at','>',now())->count()]);}
 public function index(Request $request){$status=$request->validate(['status'=>'nullable|in:draft,review,scheduled,published,archived'])['status']??null;return view('admin.index',['articles'=>Article::with('category')->when($status,fn($q)=>$q->where('status',$status))->latest('updated_at')->paginate(25)->withQueryString(),'status'=>$status]);}
 public function create(){return view('admin.edit',['article'=>new Article(['kind'=>'analysis','status'=>'draft','indexable'=>true]),'categories'=>Category::orderBy('position')->get()]);}
 public function edit(Article $article){return view('admin.edit',['article'=>$article,'categories'=>Category::orderBy('position')->get()]);}
 private function data(Request $r): array {
  $d=$r->validate(['category_id'=>'required|exists:categories,id','title'=>'required|string|max:200','excerpt'=>'required|string|max:500','body'=>'required|string|max:100000','sources'=>'nullable|string|max:12000','correction'=>'nullable|string|max:3000','kind'=>'required|in:news,analysis,opinion,explainer,fact-check','status'=>'required|in:draft,review,scheduled,published,archived','publish_at'=>'nullable|date_format:Y-m-d\TH:i|required_if:status,scheduled','seo_title'=>'nullable|string|max:70','seo_description'=>'nullable|string|max:170','illustration'=>['nullable',Rule::in(['governance','city','innovation','education'])],'version'=>'nullable|integer|min:1']);
  if(in_array($d['status'],['published','scheduled'],true)&&trim($d['body'])==='')throw ValidationException::withMessages(['body'=>'Article text is required.']);
  $d['featured']=$r->boolean('featured');$d['indexable']=$r->boolean('indexable');return $d;
 }
 private function recordAudit(Request $r,string $event,Article $a){DB::table('audit_logs')->insert(['user_id'=>$r->user()->id,'event'=>$event,'subject'=>'Article #'.$a->id,'created_at'=>now(),'updated_at'=>now()]);DB::table('article_revisions')->insert(['user_id'=>$r->user()->id,'article_id'=>$a->id,'snapshot'=>json_encode($a->getAttributes(),JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);}
 public function store(Request $r){$d=$this->data($r);unset($d['version']);$d['slug']=Str::limit(Str::slug($d['title']),185,'').'-'.Str::lower(Str::random(10));$d['user_id']=$r->user()->id;$d['publish_at']=$d['status']==='published'?now():($d['publish_at']??null);$d['content_updated_at']=now();$a=DB::transaction(function()use($d,$r){$a=Article::create($d);$this->recordAudit($r,'article.created',$a);return $a;});return redirect()->route('admin.edit',$a)->with('message','Article created.');}
 public function update(Request $r,Article $article){$d=$this->data($r);DB::transaction(function()use($r,$article,$d){$a=Article::whereKey($article->id)->lockForUpdate()->firstOrFail();if((int)($d['version']??0)!==$a->revision)throw ValidationException::withMessages(['title'=>'This article changed after you opened it. Reload before saving.']);unset($d['version']);$d['revision']=$a->revision+1;if($d['status']==='published')$d['publish_at']=$a->isVisible()?$a->publish_at:now();$d['content_updated_at']=now();$a->update($d);$this->recordAudit($r,'article.updated',$a);});return back()->with('message','Article saved.');}
 public function preview(Article $article){$article->load('category.parent','author');return view('article',['article'=>$article,'related'=>collect(),'schema'=>null,'preview'=>true]);}
 public function revisions(Article $article){return view('admin.revisions',['article'=>$article,'revisions'=>DB::table('article_revisions')->where('article_id',$article->id)->latest('id')->paginate(20)]);}
 public function analytics(){return view('admin.analytics',['days'=>DB::table('article_views')->select('day',DB::raw('SUM(views) AS total'))->where('day','>=',now()->subDays(29)->toDateString())->groupBy('day')->orderByDesc('day')->get(),'top'=>DB::table('article_views')->join('articles','articles.id','=','article_views.article_id')->select('articles.id','articles.title',DB::raw('SUM(article_views.views) AS total'))->where('day','>=',now()->subDays(29)->toDateString())->groupBy('articles.id','articles.title')->orderByDesc('total')->limit(20)->get()]);}
 public function audit(){return view('admin.audit',['logs'=>DB::table('audit_logs')->leftJoin('users','users.id','=','audit_logs.user_id')->select('audit_logs.*','users.name')->latest('audit_logs.id')->paginate(40)]);}
}
