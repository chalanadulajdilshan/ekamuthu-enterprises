@extends('layouts.app')
@section('title', 'Sub Categories')

@section('content')
<div class="page-head">
    <a href="{{ route('categories.index') }}" class="btn btn-ghost"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>Sub Categories</h2>
    <div class="spacer"></div>
    <form method="get" style="display:inline">
        <select class="input" name="category" onchange="this.form.submit()">
            <option value="">All categories</option>
            @foreach ($categories as $c)
                <option value="{{ $c->id }}" @selected(request('category') == $c->id)>{{ $c->name }} ({{ $c->code }})</option>
            @endforeach
        </select>
    </form>
    <button class="btn btn-primary" data-open="mNew"><i class="fa-solid fa-plus"></i> New Sub Category</button>
</div>

<div class="card">
    <table class="table">
        <thead><tr><th>Category</th><th>Code</th><th>Name</th><th class="num">Products</th><th>Status</th><th></th></tr></thead>
        <tbody>
        @forelse ($subs as $s)
            <tr>
                <td>{{ $s->category->name }} <span class="muted">({{ $s->category->code }})</span></td>
                <td><code>{{ $s->code }}</code></td>
                <td><b>{{ $s->name }}</b></td>
                <td class="num">{{ number_format($s->products_count) }}</td>
                <td>{!! $s->is_active ? '<span class="badge badge-green">Active</span>' : '<span class="badge badge-gray">Hidden</span>' !!}</td>
                <td style="text-align:right;white-space:nowrap">
                    <button class="btn btn-sm" data-edit="mEdit" data-action="{{ route('sub-categories.update', $s) }}"
                            data-json="{{ json_encode($s->only(['category_id', 'name', 'code', 'is_active'])) }}"><i class="fa-solid fa-pen"></i></button>
                    <form method="post" action="{{ route('sub-categories.destroy', $s) }}" style="display:inline" data-confirm="Delete {{ $s->name }}?">
                        @csrf @method('DELETE')<button class="btn btn-sm"><i class="fa-regular fa-trash-can" style="color:var(--red-600)"></i></button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted" style="text-align:center;padding:24px">No sub categories yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

@foreach (['mNew' => ['New Sub Category', route('sub-categories.store'), 'POST'], 'mEdit' => ['Edit Sub Category', '', 'PUT']] as $id => [$title, $action, $verb])
<div class="modal-bg" id="{{ $id }}">
    <div class="modal">
        <form method="post" action="{{ $action }}">
            @csrf @if ($verb === 'PUT') @method('PUT') @endif
            <div class="modal-head"><h3>{{ $title }}</h3><button type="button" class="x" data-close>&times;</button></div>
            <div class="modal-body">
                <div class="field">
                    <label class="lbl">Category *</label>
                    <select class="input" name="category_id" required>
                        @foreach ($categories as $c)
                            <option value="{{ $c->id }}" @selected(request('category') == $c->id)>{{ $c->name }} ({{ $c->code }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="grid-2">
                    <div class="field"><label class="lbl">Name *</label><input class="input" name="name" required maxlength="80"></div>
                    <div class="field"><label class="lbl">Code (blank = first 2 letters)</label><input class="input" name="code" maxlength="4" style="text-transform:uppercase"></div>
                </div>
                <input type="hidden" name="is_active" value="0">
                <label class="check"><input type="checkbox" name="is_active" value="1" checked> Active</label>
            </div>
            <div class="modal-foot"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-primary">Save</button></div>
        </form>
    </div>
</div>
@endforeach
@endsection
