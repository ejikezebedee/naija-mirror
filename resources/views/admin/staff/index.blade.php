@extends('layouts.admin')
@section('title', 'Staff and access')
@section('content')
<div class="admin-heading"><div><div class="kicker">Administration / Staff</div><h1>Staff and access</h1><p>Accounts are created by invitation only. Changing a role or disabling an account signs that person out everywhere.</p></div></div>
@if($newLink)
    <div class="panel notice-strong" role="status">
        <h2>Invitation link (shown once)</h2>
        <p><input readonly value="{{ $newLink }}" aria-label="Invitation link" data-select-on-focus></p>
        <p class="muted">Send it through a trusted channel. It expires in {{ config('newsroom.invitation_hours') }} hours and works once.</p>
    </div>
@endif
<div class="editor-grid">
    <div class="panel table-scroll">
        <table>
            <caption class="sr">Staff accounts</caption>
            <thead><tr><th scope="col">Name</th><th scope="col">Role and access</th><th scope="col">2-step</th><th scope="col">Last sign-in (UTC)</th><th scope="col">Actions</th></tr></thead>
            <tbody>
            @foreach($staff as $member)
                @php($editable = in_array($member->role, $assignable, true) && ! $member->is(auth()->user()))
                <tr>
                    <td>{{ $member->name }}@if(! $member->is_active) <span class="pill">Disabled</span>@endif</td>
                    <td>
                        @if($editable)
                            <form method="post" action="{{ route('admin.staff.update', $member) }}" class="inline-form">
                                @csrf @method('PUT')
                                <label class="sr" for="role-{{ $member->id }}">Role for {{ $member->name }}</label>
                                <select id="role-{{ $member->id }}" name="role">@foreach($assignable as $role)<option value="{{ $role->value }}" @selected($member->role === $role)>{{ $role->label() }}</option>@endforeach</select>
                                <label class="sr" for="active-{{ $member->id }}">Access for {{ $member->name }}</label>
                                <select id="active-{{ $member->id }}" name="is_active"><option value="1" @selected($member->is_active)>Active</option><option value="0" @selected(! $member->is_active)>Disabled</option></select>
                                <button>Update</button>
                            </form>
                        @else
                            {{ $member->role->label() }}
                        @endif
                        @if($editable && $member->role->isStaff() && \App\Support\Tables::ready('staff_grants'))
                            @foreach($member->grants as $grant)<form method="post" action="{{ route('admin.staff.grant.delete', [$member, $grant]) }}" class="inline">@csrf @method('DELETE')<span class="pill">{{ $grant->label() }}</span> <button class="link-button">Take back<span class="sr"> {{ $grant->label() }}</span></button></form>@endforeach
                            @if(collect(\App\Enums\Role::GRANTABLE)->keys()->contains(fn ($ability) => ! $member->role->can($ability)))<details><summary>Give one more right</summary>
                                <form method="post" action="{{ route('admin.staff.grant', $member) }}" class="inline-form">@csrf
                                    <label class="sr" for="right-{{ $member->id }}">Right for {{ $member->name }}</label>
                                    <select id="right-{{ $member->id }}" name="ability">@foreach(\App\Enums\Role::GRANTABLE as $ability => $name)@unless($member->role->can($ability))<option value="{{ $ability }}">{{ $name }}</option>@endunless @endforeach</select>
                                    <label>Until (empty: no end)<input type="date" name="until" min="{{ now()->toDateString() }}"></label>
                                    <button>Give</button>
                                </form>
                            </details>@endif
                        @endif
                    </td>
                    <td>{{ $member->hasMfa() ? 'On' : 'Not set up' }}</td>
                    <td>{{ $member->last_login_at?->format('Y-m-d H:i') ?? '—' }}</td>
                    <td>
                        @if($editable)
                            <form method="post" action="{{ route('admin.staff.revoke', $member) }}" class="inline">@csrf<button class="link-button">Sign out everywhere</button></form>
                            @if($member->hasMfa())<form method="post" action="{{ route('admin.staff.reset-mfa', $member) }}" class="inline">@csrf<button class="link-button">Reset 2-step</button></form>@endif
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <div>
        <form class="panel" method="post" action="{{ route('admin.staff.invite') }}">
            @csrf
            <h2>Invite a colleague</h2>
            <label>Email<input type="email" name="email" required maxlength="255"></label>
            <label>Role<select name="role">@foreach($assignable as $role)@if($role->value !== 'reader')<option value="{{ $role->value }}">{{ $role->label() }}</option>@endif @endforeach</select></label>
            <button class="primary">Create invitation</button>
        </form>
        <details class="panel">
            <summary><strong>What each role can do</strong></summary>
            <dl class="role-guide">
                @foreach(\App\Enums\Role::cases() as $role)
                    @if($role->value !== 'reader' && $role->isPerson())<dt>{{ $role->label() }}</dt><dd>{{ $role->summary() }}</dd>@endif
                @endforeach
            </dl>
            <p class="muted">Section editors and multimedia producers are tied to sections through <a href="{{ route('admin.desks') }}">Desks</a>.</p>
        </details>
        <div class="panel">
            <h2>Pending invitations</h2>
            <ul class="plain-list">
                @forelse($invitations as $invitation)
                    <li>{{ $invitation->email }} · {{ $invitation->role->label() }} · @if($invitation->revoked_at) revoked @elseif($invitation->expires_at->isPast()) expired @else expires {{ $invitation->expires_at->format('Y-m-d H:i') }} UTC
                        <form method="post" action="{{ route('admin.staff.invitations.revoke', $invitation) }}" class="inline">@csrf<button class="link-button">Revoke</button></form>@endif
                    </li>
                @empty
                    <li class="muted">None.</li>
                @endforelse
            </ul>
        </div>
        <div class="panel">
            <h2>Roles</h2>
            <dl class="snapshot">
                <dt>Owner</dt><dd>Everything, including integrations and creating owners/administrators.</dd>
                <dt>Administrator</dt><dd>Staff, settings, audit log, plus all editor powers.</dd>
                <dt>Editor</dt><dd>Edit, approve (not own work) and publish; media, taxonomy, SEO, audience.</dd>
                <dt>Author</dt><dd>Write own drafts and submit for review; upload media.</dd>
                <dt>Fact-checker</dt><dd>Verify sources and sign off fact-check verdicts; read the library.</dd>
                <dt>Analyst</dt><dd>Read-only library and analytics.</dd>
            </dl>
        </div>
    </div>
</div>
@endsection
