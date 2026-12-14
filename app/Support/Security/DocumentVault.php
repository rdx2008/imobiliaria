<?php

namespace App\Support\Security;

use App\Models\PropertyDocument;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Cofre de documentos: o arquivo nunca toca o disco em claro.
 *
 * - AES-256-GCM (cifra autenticada). Formato do arquivo: IV (12) + tag (16) + cifrado.
 * - Chave própria por documento, derivada da chave do app (HKDF) com a
 *   imobiliária e o UUID do documento. Vazar um arquivo ou trocar dois
 *   arquivos de lugar no disco não abre nada: a tag não confere.
 * - O UUID e a imobiliária entram como dado autenticado (AAD).
 * - Trocar APP_KEY sem recifrar torna os documentos ilegíveis: faça backup da chave.
 */
class DocumentVault
{
    private const CIPHER = 'aes-256-gcm';

    private const DISK = 'local';

    public function store(PropertyDocument $document, string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $this->key($document), OPENSSL_RAW_DATA, $iv, $tag, $this->aad($document), 16);

        if ($cipher === false) {
            throw new RuntimeException('Falha ao cifrar o documento.');
        }

        $path = 'documents/'.$document->tenant_id.'/'.$document->uuid.'.bin';

        if (! Storage::disk(self::DISK)->put($path, $iv.$tag.$cipher)) {
            throw new RuntimeException('Falha ao gravar o documento.');
        }

        return $path;
    }

    /** @throws RuntimeException se o arquivo sumiu, foi alterado ou não é deste documento */
    public function read(PropertyDocument $document): string
    {
        $raw = Storage::disk(self::DISK)->get($document->path);

        if (! is_string($raw) || strlen($raw) < 29) {
            throw new RuntimeException('Documento indisponível.');
        }

        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, $this->key($document), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $this->aad($document));

        if ($plain === false || ! hash_equals($document->sha256, hash('sha256', $plain))) {
            throw new RuntimeException('Documento corrompido ou adulterado.');
        }

        return $plain;
    }

    public function delete(PropertyDocument $document): void
    {
        Storage::disk(self::DISK)->delete($document->path);
    }

    private function key(PropertyDocument $document): string
    {
        $appKey = (string) config('app.key');
        $master = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7)) : $appKey;

        return hash_hkdf('sha256', $master, 32, 'property-document|'.$this->aad($document));
    }

    private function aad(PropertyDocument $document): string
    {
        return $document->tenant_id.'|'.$document->uuid;
    }
}
