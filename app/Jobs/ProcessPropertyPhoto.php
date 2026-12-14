<?php

namespace App\Jobs;

use App\Models\PropertyPhoto;
use App\Models\Tenant;
use App\Support\Tenancy\CurrentTenant;
use GdImage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Processa a foto enviada:
 * 1. Confere o tipo pelo CONTEÚDO (não pela extensão): só JPEG, PNG e WebP.
 * 2. Recusa imagens gigantes antes de decodificar (bomba de descompressão).
 * 3. Aplica a orientação do EXIF e reencoda em JPEG: o arquivo final não
 *    carrega EXIF, GPS, modelo do aparelho nem qualquer payload anexado.
 * 4. Gera miniatura e apaga o original.
 *
 * Roda no contexto do tenant informado (S-04): nunca depende da requisição.
 */
class ProcessPropertyPhoto implements ShouldQueue
{
    use Queueable;

    public const MAX_PIXELS = 30_000_000;

    public const LARGE = 1920;

    public const THUMB = 480;

    public int $tries = 2;

    public function __construct(public int $tenantId, public int $photoId) {}

    public function handle(CurrentTenant $context): void
    {
        $tenant = Tenant::findOrFail($this->tenantId);

        $context->runAs($tenant, function () use ($tenant) {
            $photo = PropertyPhoto::with('property')->find($this->photoId);

            if (! $photo || $photo->status !== 'pending' || ! $photo->original_path) {
                return;
            }

            $disk = Storage::disk('local');

            try {
                $image = $this->decode($disk->path($photo->original_path));

                $dir = 'tenants/'.$tenant->uuid.'/properties/'.$photo->property->uuid.'/photos';
                $name = Str::random(40);

                $large = $this->resize($image, self::LARGE);
                $thumb = $this->resize($image, self::THUMB);

                $disk->put($dir.'/'.$name.'.jpg', $this->encode($large, 82));
                $disk->put($dir.'/'.$name.'_thumb.jpg', $this->encode($thumb, 75));

                $photo->path = $dir.'/'.$name.'.jpg';
                $photo->thumb_path = $dir.'/'.$name.'_thumb.jpg';
                $photo->width = imagesx($large);
                $photo->height = imagesy($large);
                $photo->status = 'ready';
                $photo->processed_at = now();

                if (! PropertyPhoto::where('property_id', $photo->property_id)->where('is_cover', true)->exists()) {
                    $photo->is_cover = true;
                }
            } catch (Throwable $e) {
                Log::warning('Foto de imóvel recusada no processamento', ['photo' => $photo->uuid, 'reason' => $e->getMessage()]);
                $photo->status = 'failed';
            } finally {
                $disk->delete($photo->original_path);
                $photo->original_path = null;
                $photo->save();
            }
        });
    }

    private function decode(string $file): GdImage
    {
        $info = @getimagesize($file);

        if (! $info || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('Arquivo não é uma imagem JPEG, PNG ou WebP.');
        }

        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new RuntimeException('Imagem acima de '.(self::MAX_PIXELS / 1_000_000).' megapixels.');
        }

        ini_set('memory_limit', '512M');

        $image = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
            IMAGETYPE_PNG => @imagecreatefrompng($file),
            IMAGETYPE_WEBP => @imagecreatefromwebp($file),
        };

        if (! $image) {
            throw new RuntimeException('Imagem corrompida.');
        }

        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($file)['Orientation'] ?? 1);
            $image = match ($orientation) {
                3 => imagerotate($image, 180, 0),
                6 => imagerotate($image, -90, 0),
                8 => imagerotate($image, 90, 0),
                default => $image,
            };
        }

        return $image;
    }

    private function resize(GdImage $image, int $max): GdImage
    {
        [$w, $h] = [imagesx($image), imagesy($image)];
        $ratio = min(1, $max / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio))];

        // Sempre copia para uma tela nova: nada do arquivo original sobrevive.
        $canvas = imagecreatetruecolor($nw, $nh);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return $canvas;
    }

    private function encode(GdImage $image, int $quality): string
    {
        ob_start();
        imageinterlace($image, true);
        imagejpeg($image, null, $quality);

        return (string) ob_get_clean();
    }
}
