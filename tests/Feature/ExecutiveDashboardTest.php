<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Assignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Executive dashboard: real counts only, and only for the senior roles. */
class ExecutiveDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sees_publishing_workload_and_honest_revenue(): void
    {
        $owner = $this->staff(Role::Owner);
        $writer = $this->staff(Role::Author, ['name' => 'Ada Writer']);
        $this->published($writer, $this->category('politics'), ['slug' => 'one', 'first_published_at' => now()->subDays(2)]);
        $this->published($writer, $this->category('politics'), ['slug' => 'two', 'first_published_at' => now()->subDays(40)]);
        $this->article($writer, null, ['status' => 'review']);
        Assignment::create(['title' => 'Late job', 'type' => 'story', 'priority' => 'normal', 'assignee_id' => $writer->id, 'due_at' => now()->subDay()]);

        $html = $this->signIn($owner)->get('/admin/executive')->assertOk()
            ->assertSee('Executive dashboard')->assertSee('Ada Writer')->assertSee('1 waiting for review')->assertSee('1 overdue')
            ->assertSee('not connected yet')->getContent();
        $this->assertMatchesRegularExpression('#<strong>1</strong> stories published#', $html, 'only the story first published inside the 28 days counts');
        $this->signIn($owner)->get('/admin/executive?days=90')->assertOk()->assertSee('The last 90 days');
        $this->signIn($owner)->get('/admin/executive?days=5')->assertSessionHasErrors('days');
    }

    public function test_only_senior_roles_see_it(): void
    {
        $this->signIn($this->staff(Role::EditorInChief))->get('/admin/executive')->assertOk();
        $this->signIn($this->staff(Role::Editor))->get('/admin/executive')->assertForbidden();
        $this->signIn($this->staff(Role::Author))->get('/admin/executive')->assertForbidden();
    }
}
