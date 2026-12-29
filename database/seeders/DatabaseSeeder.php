<?php
namespace Database\Seeders;
use App\Models\{Category,Article,User};
use Illuminate\Database\Seeder;
class DatabaseSeeder extends Seeder {
 public function run(): void {
 $names=['Politics','Business','Technology','Africa','World','Education','Science','Health','Culture','Entertainment','Sports','Opinion'];
 foreach($names as $i=>$name){Category::firstOrCreate(['slug'=>strtolower($name)],['name'=>$name,'description'=>\App\Support\SectionIntroductions::TEXTS[strtolower($name)],'position'=>$i]);}
 // Global coverage: on a new database the migration ran before World existed, so Asia and Americas start at the top level; put them under World.
 Category::firstOrCreate(['slug'=>'transfer-mirror'],['name'=>'Transfer Mirror','parent_id'=>Category::where('slug','sports')->value('id'),'description'=>'Football transfers, African players abroad and the business behind the game.']);
 Category::query()->whereIn('slug',['asia','americas'])->whereNull('parent_id')->update(['parent_id'=>Category::where('slug','world')->value('id')]);
 $politics=Category::where('slug','politics')->firstOrFail();foreach(['Nigeria','African Politics','European Politics','International Politics','Elections','Governance','Geopolitics','Investigations','Fact Check','Public Policy'] as $i=>$name){$slug=\Illuminate\Support\Str::slug($name);Category::firstOrCreate(['slug'=>$slug],['name'=>$name,'description'=>'Political coverage: '.$name.'.','position'=>20+$i,'parent_id'=>$politics->id]);}
 if(!app()->environment('local','testing')||config('site.indexable'))return;
 $author=User::firstOrCreate(['email'=>'demo-author@example.invalid'],['name'=>'Sample Editorial Desk','password'=>\Illuminate\Support\Str::random(64),'role'=>'reader']);
 $samples=[['governance','A closer look at governance and public accountability','What transparent institutions and meaningful civic participation can look like.','governance'],['business','The building blocks of a resilient local economy','Exploring enterprise, skills and infrastructure.','city'],['technology','Understanding the next wave of digital innovation','A reader-friendly guide to technology and its implications.','innovation'],['education','Skills, learning and the future of opportunity','A closer look at practical education and lifelong learning.','education'],['africa','Connecting communities across the continent','An introduction to regional cooperation and shared priorities.','city'],['world','Understanding international cooperation','Context for exploring global institutions and public policy.','governance'],['elections','How election reporting should be verified','A guide to separating official results, projections and opinion.','governance']];
 foreach($samples as $i=>[$slug,$title,$excerpt,$image]){Article::firstOrCreate(['slug'=>'demo-'.$slug],['category_id'=>Category::where('slug',$slug)->value('id'),'user_id'=>$author->id,'title'=>$title,'excerpt'=>$excerpt,'body'=>"This is illustrative editorial content for the development edition, not a published news report.\n\nReplace this sample with independently sourced reporting before launching the platform. The newsroom can use this space for evidence, context and clearly attributed perspectives.",'kind'=>'analysis','status'=>'published','publish_at'=>now()->subHours($i),'content_updated_at'=>now(),'illustration'=>$image,'featured'=>$i===0,'indexable'=>false]);}
 }
}
