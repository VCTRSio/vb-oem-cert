<?php

declare(strict_types=1);

namespace Vctrs\Plugins\VbOemCert\Support;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * One active certification per staff member, brand and name. The database index decides, so
 * two requests at once cannot both win; this turns its refusal into a 409 the UI can show.
 */
final class UniqueCertification
{
    public const INDEX = 'oem_cert_staff_certs_staff_brand_cert_unique';

    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function write(Closure $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException $e) {
            throw_unless(str_contains($e->getMessage(), self::INDEX), $e);

            throw new HttpResponseException(ApiResponse::error(
                'This staff member already has this certification for this brand.',
                409,
            ));
        }
    }
}
