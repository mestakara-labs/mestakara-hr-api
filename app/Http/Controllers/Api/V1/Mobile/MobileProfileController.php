<?php

namespace App\Http\Controllers\Api\V1\Mobile;

use App\Http\Controllers\Controller;
use App\Models\EmployeeEducation;
use App\Models\EmployeeFamilyMember;
use App\Support\LocalTime;
use App\Support\Mobile\MobileResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /mobile/profile — data diri karyawan, hanya baca (dikelola Admin SDM). Nomor KTP & rekening disamarkan.
 * Bentuk: mock_profile.dart.
 */
class MobileProfileController extends Controller
{
    /**
     * Data diri
     */
    public function __invoke(Request $request): JsonResponse
    {
        $employee = $request->user()->employee->load(['educations', 'familyMembers', 'bankAccounts']);
        $bank = $employee->bankAccountOn(LocalTime::today());

        return MobileResponse::ok([
            'full_name' => $employee->name,
            'nik' => $employee->nik,
            'registration_number' => $employee->registration_number,
            'id_card_number_masked' => self::mask($employee->ktp_number, 4, 4),
            'gender' => $employee->gender,
            'birth_place' => $employee->birth_place,
            'birth_date' => $employee->birth_date?->toDateString(),
            'religion' => $employee->religion,
            'marital_status' => $employee->marital_status,
            'phone' => $employee->phone,
            'whatsapp' => $employee->whatsapp,
            'email' => $employee->email,
            'address' => $employee->address,
            'educations' => collect($employee->educationsFromHighest())->map(fn (EmployeeEducation $education) => [
                'level' => $education->level,
                'institution' => $education->institution,
                'major' => $education->major,
                'graduation_year' => $education->graduation_year === null ? null : (int) $education->graduation_year,
            ])->values(),
            'family' => $employee->familyMembers->map(fn (EmployeeFamilyMember $member) => [
                'name' => $member->name,
                'relation' => $member->relationship,
                'birth_date' => $member->birth_date?->toDateString(),
            ])->values(),
            'bank_accounts' => $bank === null ? [] : [[
                'bank_name' => $bank->bank_name,
                'account_number_masked' => self::mask($bank->account_number, 0, 4),
                'account_holder' => $bank->account_holder,
            ]],
        ]);
    }

    /** "3203123456780007" → "3203 •••• •••• 0007" (kepala & ekor terlihat). */
    public static function mask(?string $value, int $head, int $tail): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $digits = preg_replace('/\s+/', '', $value);
        if (mb_strlen($digits) <= $head + $tail) {
            return str_repeat('•', mb_strlen($digits));
        }

        $parts = array_filter([$head > 0 ? mb_substr($digits, 0, $head) : null, '•••• ••••', mb_substr($digits, -$tail)]);

        return implode(' ', $parts);
    }
}
