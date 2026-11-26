@extends('layouts.app')
@section('title', 'Brands')

@section('content')
<div class="page-head">
    <a href="{{ route('products.index') }}" class="btn btn-ghost"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>Brands</h2>
    <div class="spacer"></div>
    <button class="btn btn-primary" data-open="mNew"><i class="fa-solid fa-plus"></i> New Brand</button>
</div>

<div class="card">
    <table class="table">
        <thead><tr><th>Code</th><th>Name</th><th class="num">Products</th><th>Status</th><th></th></tr></thead>
        <tbody>
        @forelse ($brands as $b)
            <tr>
                <td><code>{{ $b->code }}</code></td>
                <td><b>{{ $b->name }}</b></td>
                <td class="num">{{ number_format($b->products_count) }}</td>
                <td>{!! $b->is_active ? '<span class="badge badge-green">Active</span>' : '<span class="badge badge-gray">Hidden</span>' !!}</td>
                <td style="text-align:right;white-space:nowrap">
                    <button class="btn btn-sm" data-edit="mEdit" data-action="{{ route('brands.update', $b) }}"
                            data-json="{{ json_encode($b->only(['name', 'code', 'is_active'])) }}"><i class="fa-solid fa-pen"></i></button>
                    <form method="post" action="{{ route('brands.destroy', $b) }}" style="display:inline" data-confirm="Delete {{ $b->name }}?">
                        @csrf @method('DELETE')<button class="btn btn-sm"><i class="fa-regular fa-trash-can" style="color:var(--red-600)"></i></button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted" style="text-align:center;padding:24px">No brands yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

@foreach (['mNew' => ['New Brand', route('brands.store'), 'POST'], 'mEdit' => ['Edit Brand', '', 'PUT']] as $id => [$title, $action, $verb])
<div class="modal-bg" id="{{ $id }}">
    <div class="modal">
        <form method="post" action="{{ $action }}">
            @csrf @if ($verb === 'PUT') @method('PUT') @endif
            <div class="modal-head"><h3>{{ $title }}</h3><button type="button" class="x" data-close>&times;</button></div>
            <div class="modal-body">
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
