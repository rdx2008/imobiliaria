<?php

namespace App\Actions;

use App\Jobs\ProcessPropertyPhoto;
use App\Models\Property;
use App\Models\PropertyPhoto;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Recebe fotos já validadas (tipo e tamanho), guarda o original em disco
 * PRIVADO com nome aleatório sob a pasta do tenant (S-09) e enfileira o
 * processamento, que remove EXIF/GPS antes de qualquer exibição.
 */
class StorePropertyPhotos
{
    public const MAX_PER_PROPERTY = 60;

    public function __construct(private CurrentTenant $context) {}

    /** @param list<UploadedFile> $files */
    public function handle(Property $property, array $files, int $userId): int
    {
        $tenant = $this->context->get();

        $photos = DB::transaction(function () use ($property, $files, $userId, $tenant) {
            Property::whereKey($property->getKey())->lockForUpdate()->first();

            $count = PropertyPhoto::where('property_id', $property->id)->count();

            if ($count + count($files) > self::MAX_PER_PROPERTY) {
                throw ValidationException::withMessages([
                    'photos' => 'Limite de '.self::MAX_PER_PROPERTY.' fotos por imóvel. Este imóvel já tem '.$count.'.',
                ]);
            }

            $position = (int) PropertyPhoto::where('property_id', $property->id)->max('position');
            $created = [];

            foreach ($files as $file) {
                $dir = 'tenants/'.$tenant->uuid.'/properties/'.$property->uuid.'/originals';
                $path = $file->storeAs($dir, Str::random(40), 'local');

                $photo = new PropertyPhoto;
                $photo->property_id = $property->id;
                $photo->original_path = $path;
                $photo->position = ++$position;
                $photo->uploaded_by = $userId;
                $photo->save();

                $created[] = $photo;
            }

            return $created;
        });

        foreach ($photos as $photo) {
            ProcessPropertyPhoto::dispatch($tenant->id, $photo->id);
        }

        return count($photos);
    }
}
