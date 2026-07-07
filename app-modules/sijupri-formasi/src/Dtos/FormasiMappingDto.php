<?php

namespace Eyegil\SijupriFormasi\Dtos;

use Eyegil\Base\Dtos\BaseDto;

class FormasiMappingDto extends BaseDto
{
    public $id;
    public $formasi_detail_id;
    public $participant_id;
    public $ukom_grade_id;
    

    public function validateCreate()
    {
        return $this->validate([
            "formasi_detail_id" => "required|string",
            "participant_id"    => "required|string",
            "ukom_grade_id"     => "required|string",
        ]);
    }
}
