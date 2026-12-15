<?php

namespace Eyegil\SijupriMaintenance\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Eyegil\Base\Pageable;
use Eyegil\SijupriMaintenance\Dtos\SuratRekomTemplateDto;
use Eyegil\SijupriMaintenance\Models\Counter;
use Eyegil\SijupriMaintenance\Models\SuratRekomProcess;
use Eyegil\SijupriMaintenance\Models\SuratRekomTemplate;
use Eyegil\SijupriUkom\Models\UkomGrade;
use Eyegil\SijupriUkom\Services\ParticipantUkomService;
use Eyegil\Base\Exceptions\BusinessException;
use Eyegil\SijupriSiap\Models\JF;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class SuratRekomTemplateService
{

    private const CODE = "REKOM_UKOM";

    public function __construct(
        private ParticipantUkomService $participantUkomService,
        private CounterService $counterService
    ) {
    }

    public function findSearch(Pageable $pageable)
    {
        return $pageable->setOrderQueries(function (Pageable $instance, $query) {
            if (empty($instance->sort)) {
                $query->orderBy($instance->getTable() . '.date_created', 'desc');
            }
        })->search(SuratRekomProcess::class);
    }

    public function findTemplate($code)
    {
        return SuratRekomTemplate::findOrThrowNotFound($code);
    }

    public function download(string $id)
    {
        $suratRekomProcess = SuratRekomProcess::where("status", "FINISHED")
            ->where("id", $id)->firstOrThrowNotFound();

        return storage_path('app/rekom/' . $suratRekomProcess->file_name);
    }

    public function delete(string $id)
    {
        DB::transaction(function () use ($id) {
            $suratRekomProcess = SuratRekomProcess::where("status", "FINISHED")
                ->where("id", $id)->firstOrThrowNotFound();

            $rarFilePath = storage_path('app/rekom' . $suratRekomProcess->file_name ?? '');
            if (file_exists($rarFilePath)) {
                unlink($rarFilePath);
            }

            $suratRekomProcess->delete();
        });
    }

    public function setUpRekom(SuratRekomTemplateDto $suratRekomTemplateDto)
    {
        DB::transaction(function () use ($suratRekomTemplateDto) {
            $suratRekomTemplate = SuratRekomTemplate::findOrThrowNotFound($suratRekomTemplateDto->code);

            $result = $suratRekomTemplate->base_template;
            foreach ($suratRekomTemplateDto->parameters as $key => $parameter) {
                $result = str_replace('{{$' . $key . '}}', $parameter, $result);
            }

            $suratRekomTemplate->template = $result;
            $suratRekomTemplate->save();
        });
    }

    public function generateUkomRekom()
    {
        set_time_limit(900);

        $ukomGradeList = UkomGrade::with([
            "participantUkom.pendidikanTerakhir",
            "participantUkom.nextJabatan",
            "participantUkom.nextJenjang",
            "participantUkom.unitKerja.instansi",
            "participantUkom.pangkat"
        ])
            ->whereHas("participantUkom", function ($query) {
                $query->whereNull("rekomendasi");
            })->where("passed", true)
            ->get();

        $suratRekomTemplate = SuratRekomTemplate::findOrThrowNotFound(self::CODE);

        $files = [];

        $rarFileName = Carbon::now()->format('Ymd_His') . '.rar';

        $suratRekomProcess = new SuratRekomProcess();
        $suratRekomProcess->type = "generate_ukom";
        $suratRekomProcess->status = "IN_PROCESS";
        $suratRekomProcess->file_name = $rarFileName;
        $suratRekomProcess->saveWithUUid();


        $qrSize = 300; // Fixed size of your QR code
        $logoPath = storage_path('app/assets/logo.png');
        $resizedLogo = null;
        $logoX = 0;
        $logoY = 0;
        $newLogoWidth = 0;
        $newLogoHeight = 0;
        try {
            if ($ukomGradeList->isEmpty()) {
                throw new BusinessException("nothing to generate", "");
            }

            if (file_exists($logoPath)) {
                $logo = imagecreatefrompng($logoPath);
                $logoWidth = imagesx($logo);
                $logoHeight = imagesy($logo);

                // Calculate new dimensions (1/5th of the QR width)
                $newLogoWidth = $qrSize / 5;
                $newLogoHeight = ($logoHeight / $logoWidth) * $newLogoWidth;

                // Create the resized logo canvas
                $resizedLogo = imagecreatetruecolor($newLogoWidth, $newLogoHeight);
                imagealphablending($resizedLogo, false);
                imagesavealpha($resizedLogo, true);

                // Resize the logo
                imagecopyresampled(
                    $resizedLogo,
                    $logo,
                    0,
                    0,
                    0,
                    0,
                    $newLogoWidth,
                    $newLogoHeight,
                    $logoWidth,
                    $logoHeight
                );

                // Calculate center coordinates
                $logoX = ($qrSize - $newLogoWidth) / 2;
                $logoY = ($qrSize - $newLogoHeight) / 2;

                imagedestroy($logo); // Free memory for the original logo
            }

            foreach ($ukomGradeList as $key => $ukomGrade) {
                $template = $suratRekomTemplate->template;

                $num_code2 = $this->counterService->counter(self::CODE, function (Counter $counter) {
                    return false;
                });

                $nip = $ukomGrade->participantUkom->nip;
                $isJf = $ukomGrade->participantUkom->participant_status === 'jf';
                $jf = JF::where("nip", $nip)->first();

                if ($isJf) {
                    $name = $jf->user->name;
                } else {
                    $name = $ukomGrade->participantUkom->name;
                }

                $pangkat = $ukomGrade->participantUkom->pangkat->name;
                $golongan = $ukomGrade->participantUkom->pangkat->golongan;
                $tmt_pangkat = Carbon::parse($ukomGrade->participantUkom->tmt_pangkat)->format('d-m-Y');
                $pendidikan = optional($ukomGrade->participantUkom->pendidikanTerakhir)->name;
                $jurusan = $ukomGrade->participantUkom->jurusan ?? "";

                $tempat_lahir = '';
                $tanggal_lahir = '';
                if ($isJf) {
                    $tempat_lahir = $jf->tempat_lahir;
                    $tanggal_lahir = Carbon::parse($jf->tanggal_lahir)->format('d-m-Y');
                } else {
                    $tempat_lahir = $ukomGrade->participantUkom->tempat_lahir;
                    $tanggal_lahir = Carbon::parse($ukomGrade->participantUkom->tanggal_lahir)->format('d-m-Y');
                }

                $participant = $ukomGrade->participantUkom;

                if ($isJf) {
                    $jenjangName = $participant->jenjang_name
                        ?? $participant->jenjang?->name;

                    $jabatan_sekarang = trim(
                        $participant->jabatan_name . ' ' . ($jenjangName ?? '')
                    );
                } else {
                    $jenjangName = $participant->jenjang_name
                        ?? $participant->jenjang?->name;

                    if (in_array($jenjangName, [null, '', '-'], true)) {
                        $jenjangName = null;
                    }

                    $jabatan_sekarang = trim(
                        $participant->jabatan_name . ' ' . ($jenjangName ?? '')
                    );
		}

 //               $jabatan_sekarang = $ukomGrade->participantUkom->jabatan_name;

                $jabatan_tujuan = $ukomGrade->participantUkom->nextJabatan->name;
                $jenjang_tujuan = $ukomGrade->participantUkom->nextJenjang->name;
                $tmt_jabatan = Carbon::parse($ukomGrade->participantUkom->tmt_jabatan)->format('d-m-Y');
                $unit_kerja_name = ucwords(strtolower($ukomGrade->participantUkom->unit_kerja_name));

                $instansi_name = '';
                if ($isJf) {
                    $instansi = $jf->instansi;

                    if ($instansi->instansi_type_code == "IT1") {
                        $instansi_name = "Kementerian Perdagangan";
                    } else if ($instansi->instansi_type_code == "IT2") {
                        $instansi_name = $instansi->name;
                    } else if ($instansi->instansi_type_code == "IT3") {
                        $instansi_name = "Pemerintahan Daerah Provinsi " . ucwords(strtolower($instansi->provinsi->name));
                    } else if ($instansi->instansi_type_code == "IT4") {
                        $instansi_name = "Pemerintahan Daerah Kabupaten " . ucwords(strtolower($instansi->kabupaten->name));
                    } else if ($instansi->instansi_type_code == "IT5") {
                        $instansi_name = "Pemerintahan Daerah Kota " . ucwords(strtolower($instansi->kota->name));
                    }
                } else {
                    $provinsi = $ukomGrade->participantUkom->provinsi;
                    $kabupatenKota = $ukomGrade->participantUkom->kabupatenKota;

                    if ($provinsi) {
                        $instansi_name = "Pemerintahan Daerah Provinsi " . ucwords(strtolower($provinsi->name ?? ''));
                    }
                    if ($kabupatenKota) {
                        if ($kabupatenKota->type == "KABUPATEN") {
                            $instansi_name = "Pemerintahan Daerah Kabupaten " . ucwords(strtolower($kabupatenKota->name ?? ''));
                        } else {
                            $instansi_name = "Pemerintahan Daerah Kota " . ucwords(strtolower($kabupatenKota->name ?? ''));
                        }
                    }

                }

                if (empty($instansi_name)) {
                    if ($ukomGrade->participantUkom->jenis_instansi == "KEMENTERIAN_ESDM") {
                        $instansi_name = "Kementerian ESDM";
                    } else {
                        $instansi_name = ucwords(str_replace('_', ' ', strtolower($ukomGrade->participantUkom->jenis_instansi ?? '')));
                    }
                }

                if ($ukomGrade->ukmsk == null && $ukomGrade->score == null) {
                    $teknis_percentage = '100';
                    $mansoskul_percentage = '0';
                    $nilai_teknis = number_format((float) $ukomGrade->ukt, 2, '.', '');
                    $bobot_teknis = number_format((float) $ukomGrade->ukt, 2, '.', '');
                    $nilai_manajerial = '-';
                    $bobot_manajerial = '-';
                } else {
                    $teknis_percentage = '50';
                    $mansoskul_percentage = '50';
                    $nilai_teknis = number_format((float) $ukomGrade->ukt, 2, '.', '');
                    $bobot_teknis = number_format((float) $ukomGrade->nb_ukt, 2, '.', '');
                    $nilai_manajerial = number_format((float) $ukomGrade->jpm, 2, '.', '');
                    $bobot_manajerial = number_format((float) $ukomGrade->ukmsk, 2, '.', '');
                }

                $nilai_akhir = number_format((float) $ukomGrade->grade, 2, '.', '');

                Log::debug('Template variables', [
                    'num_code2' => $num_code2,
                    'nip' => $nip,
                    'name' => $name,
                    'pangkat' => $pangkat,
                    'golongan' => $golongan,
                    'tmt_pangkat' => $tmt_pangkat,
                    'pendidikan' => $pendidikan,
                    'jurusan' => $jurusan,
                    'tempat_lahir' => $tempat_lahir,
                    'tanggal_lahir' => $tanggal_lahir,
                    'tmt_jabatan' => $tmt_jabatan,
                    'unit_kerja_name' => $unit_kerja_name,
                    'instansi_name' => $instansi_name,
                    'nilai_teknis' => $nilai_teknis,
                    'nilai_manajerial' => $nilai_manajerial,
                    'bobot_teknis' => $bobot_teknis,
                    'bobot_manajerial' => $bobot_manajerial,
                    'nilai_akhir' => $nilai_akhir,
                    'jabatan_sekarang' => $jabatan_sekarang,
                    'jabatan_tujuan' => $jabatan_tujuan,
                    'jenjang_tujuan' => $jenjang_tujuan,
                    'teknis_percentage' => $teknis_percentage,
                    'mansoskul_percentage' => $mansoskul_percentage,
                ]);

                $page_url = config("eyegil.client_url") . '/ukom/detail/' . $ukomGrade->participantUkom->id;
                $qr = QrCode::format('png')->size($qrSize)->errorCorrection('H')->generate($page_url);

                $qrImage = imagecreatefromstring($qr);

                // Stamp the pre-processed logo onto the QR code
                if ($resizedLogo) {
                    imagecopy(
                        $qrImage,
                        $resizedLogo,
                        $logoX,
                        $logoY,
                        0,
                        0,
                        $newLogoWidth,
                        $newLogoHeight
                    );
                }

                // Convert to base64
                ob_start();
                imagepng($qrImage);
                $imageData = ob_get_clean();
                $qr_code = base64_encode($imageData);

                imagedestroy($qrImage);


                $template = str_replace('{{$num_code2}}', $num_code2, $template);
                $template = str_replace('{{$nip}}', $nip, $template);
                $template = str_replace('{{$name}}', $name, $template);
                $template = str_replace('{{$pangkat}}', $pangkat, $template);
                $template = str_replace('{{$golongan}}', $golongan, $template);
                $template = str_replace('{{$tmt_pangkat}}', $tmt_pangkat, $template);
                $template = str_replace('{{$pendidikan}}', $pendidikan, $template);
                $template = str_replace('{{$jurusan}}', $jurusan, $template);
                $template = str_replace('{{$tempat_lahir}}', $tempat_lahir, $template);
                $template = str_replace('{{$tanggal_lahir}}', $tanggal_lahir, $template);
                $template = str_replace('{{$tmt_jabatan}}', $tmt_jabatan, $template);
                $template = str_replace('{{$unit_kerja_name}}', $unit_kerja_name, $template);
                $template = str_replace('{{$instansi_name}}', $instansi_name, $template);
                $template = str_replace('{{$nilai_teknis}}', $nilai_teknis, $template);
                $template = str_replace('{{$nilai_manajerial}}', $nilai_manajerial, $template);
                $template = str_replace('{{$bobot_teknis}}', $bobot_teknis, $template);
                $template = str_replace('{{$bobot_manajerial}}', $bobot_manajerial, $template);
                $template = str_replace('{{$nilai_akhir}}', $nilai_akhir, $template);
                $template = str_replace('{{$jabatan_sekarang}}', $jabatan_sekarang, $template);
                $template = str_replace('{{$jabatan_tujuan}}', $jabatan_tujuan, $template);
                $template = str_replace('{{$jenjang_tujuan}}', $jenjang_tujuan, $template);
                $template = str_replace('{{$teknis_percentage}}', $teknis_percentage, $template);
                $template = str_replace('{{$mansoskul_percentage}}', $mansoskul_percentage, $template);
                $template = str_replace('{{$qr_code}}', $qr_code, $template);

                $file = storage_path('app/temp');
                if (!file_exists($file)) {
                    mkdir($file, 0755, true);
                }
                $file = storage_path("app/temp/$nip.pdf");
                $pdf = Pdf::loadHTML($template)->setPaper('a4', 'portrait');
                $pdf->save($file);
                $files[] = $file;
            }

            $directory = storage_path('app/rekom');

            if (!file_exists($directory)) {
                mkdir($directory, 0755, true);
            }

            $rarFile = $directory . '/' . $rarFileName;
            $fileList = implode(' ', array_map('escapeshellarg', $files));
            $rarFileEscaped = escapeshellarg($rarFile);

            exec("rar a $rarFileEscaped $fileList", $output, $resultCode);

            if ($resultCode !== 0) {
                throw new \Exception("Failed to create RAR archive");
            }

            $suratRekomProcess->status = "FINISHED";
            $suratRekomProcess->save();

        } catch (\Throwable $th) {
            $suratRekomProcess->status = "FAILED";
            $suratRekomProcess->save();

            throw $th;
        } finally {
            foreach ($files as $key => $filePath) {
                if (file_exists($filePath)) {
                    unlink($filePath);
                }
            }
            if ($resizedLogo) {
                imagedestroy($resizedLogo);
            }
        }
    }

    public function uploadRekomendasiUkomBatch($compressed_file_base64)
    {


        $suratRekomProcess = new SuratRekomProcess();
        $suratRekomProcess->type = "generate_ukom";
        $suratRekomProcess->status = "IN_PROCESS";
        $suratRekomProcess->file_name = null;
        $suratRekomProcess->saveWithUUid();

        DB::transaction(function () use ($compressed_file_base64, $suratRekomProcess) {

            // temp unique file name
            $compressed_file_base64 = preg_replace('#^data:.*?;base64,#', '', $compressed_file_base64);

            // temp unique file name
            $rarFileName = Str::uuid() . '.rar';
            $rarFilePath = storage_path('app/temp/' . $rarFileName);
            $extractPath = storage_path('app/temp/extracted_' . Str::uuid());

            try {
                // decode base64
                $rarData = base64_decode($compressed_file_base64);

                // ensure temp dir exists
                if (!file_exists(storage_path('app/temp'))) {
                    mkdir(storage_path('app/temp'), 0777, true);
                }

                // save .rar temporarily
                file_put_contents($rarFilePath, $rarData);
                Log::info('Rar file saved to: ' . $rarFilePath);

                // extract
                mkdir($extractPath, 0777, true);

                // use unrar (server must have unrar installed)
                $command = "unrar x -y " . escapeshellarg($rarFilePath) . " " . escapeshellarg($extractPath);
                shell_exec($command);

                // move pdfs
                $files = glob($extractPath . '/*.pdf');
                $destinationPath = storage_path('app/buckets/ukom');
                if (!file_exists($destinationPath)) {
                    mkdir($destinationPath, 0777, true);
                }

                foreach ($files as $file) {
                    $filename = basename($file);
                    Log::info('' . $filename);
                    $participantUkom = $this->participantUkomService->findByNipOrEmailLatest(str_replace('.pdf', '', $filename));
                    if (!$participantUkom) {
                        continue;
                    }

                    $participantUkom->rekomendasi = "file_rekomendasi_" . $participantUkom->id . ".pdf";
                    $participantUkom->save();

                    rename($file, $destinationPath . '/' . $participantUkom->rekomendasi);
                }

                $suratRekomProcess->status = "FINISHED";
                $suratRekomProcess->save();

                return response()->json([
                    'status' => 'success',
                    'message' => 'RAR extracted and PDFs saved.',
                    'pdf_count' => count($files)
                ]);
            } catch (\Throwable $th) {
                $suratRekomProcess->status = "FAILED";
                $suratRekomProcess->save();

                throw $th;
            } finally {
                if (file_exists($rarFilePath)) {
                    unlink($rarFilePath);
                }
                $this->deleteDir($extractPath);
            }
        });
    }

    private function deleteDir($dirPath)
    {
        if (!is_dir($dirPath)) {
            return;
        }
        $objects = scandir($dirPath);
        foreach ($objects as $object) {
            if ($object != "." && $object != "..") {
                $filePath = $dirPath . DIRECTORY_SEPARATOR . $object;
                if (is_dir($filePath)) {
                    $this->deleteDir($filePath);
                } else {
                    unlink($filePath);
                }
            }
        }
        rmdir($dirPath);
    }
}