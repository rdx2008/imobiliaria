<?php

namespace App\Http\Controllers\App;

use App\Actions\StorePropertyPhotos;
use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\PropertyPhoto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fotos do imóvel. A foto é resolvida com scopeBindings: precisa pertencer ao
 * imóvel da URL, que precisa pertencer ao tenant. Arquivos ficam em disco
 * privado e só saem por esta rota autenticada (S-09).
 */
class PropertyPhotoController extends Controller
{
    public function store(Request $request, Property $property, StorePropertyPhotos $store): RedirectResponse
    {
        Gate::authorize('update', $property);

        $request->validate([
            'photos' => ['required', 'array', 'min:1', 'max:20'],
            // mimes confere o conteúdo real do arquivo (finfo), não só a extensão.
            'photos.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp', 'max:25600'],
        ], [
            'photos.*.mimes' => 'Envie apenas fotos JPG, PNG ou WebP.',
            'photos.*.mimetypes' => 'Envie apenas fotos JPG, PNG ou WebP.',
            'photos.*.max' => 'Cada foto pode ter no máximo 25 MB.',
        ]);

        $count = $store->handle($property, $request->file('photos'), $request->user()->id);

        return back()->with('status', $count.' foto(s) recebida(s). O processamento remove a localização e os dados do aparelho.');
    }

    public function show(Property $property, PropertyPhoto $photo, string $size): Response
    {
        Gate::authorize('view', $property);

        $path = $size === 'thumb' ? $photo->thumb_path : $photo->path;

        abort_unless($photo->isReady() && $path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline',
        ]);
    }

    public function move(Request $request, Property $property, PropertyPhoto $photo): RedirectResponse
    {
        Gate::authorize('update', $property);

        $direction = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];

        DB::transaction(function () use ($property, $photo, $direction) {
            $photos = PropertyPhoto::where('property_id', $property->id)
                ->orderBy('position')->orderBy('id')->lockForUpdate()->get()->values();

            $index = $photos->search(fn ($p) => $p->id === $photo->id);
            $swap = $direction === 'up' ? $index - 1 : $index + 1;

            if ($index === false || ! isset($photos[$swap])) {
                return;
            }

            $photos->splice($swap, 0, $photos->splice($index, 1)->all());

            foreach ($photos->values() as $i => $p) {
                if ($p->position !== $i + 1) {
                    $p->position = $i + 1;
                    $p->save();
                }
            }
        });

        return back();
    }

    public function cover(Property $property, PropertyPhoto $photo): RedirectResponse
    {
        Gate::authorize('update', $property);

        abort_unless($photo->isReady(), 422, 'A foto ainda não foi processada.');

        DB::transaction(function () use ($property, $photo) {
            PropertyPhoto::where('property_id', $property->id)->where('is_cover', true)->update(['is_cover' => false]);
            $photo->is_cover = true;
            $photo->save();
        });

        return back()->with('status', 'Capa atualizada.');
    }

    public function destroy(Property $property, PropertyPhoto $photo): RedirectResponse
    {
        Gate::authorize('update', $property);

        DB::transaction(function () use ($property, $photo) {
            Storage::disk('local')->delete(array_filter([$photo->path, $photo->thumb_path, $photo->original_path]));
            $wasCover = $photo->is_cover;
            $photo->delete();

            if ($wasCover) {
                PropertyPhoto::where('property_id', $property->id)->where('status', 'ready')
                    ->orderBy('position')->first()?->forceFill(['is_cover' => true])->save();
            }
        });

        return back()->with('status', 'Foto removida.');
    }
}
