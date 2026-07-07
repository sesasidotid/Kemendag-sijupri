<?php

namespace Eyegil\SijupriFormasi\Models;

use Eyegil\Base\Commons\Migration\Column;
use Eyegil\Base\Models\Updatable;
use Eyegil\SijupriUkom\Models\ParticipantUkom;
use Eyegil\SijupriUkom\Models\UkomGrade;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FormasiMapping extends Updatable
{
    use HasFactory;

    protected $table = 'for_formasi_mapping';
    protected $primaryKey = 'id';
    protected $keyType = 'string';
    public $incrementing = false;

    #[Column(["type" => "string", "primary" => true])]
    private $id;

    #[Column(["type" => "string", "foreign" => FormasiDetail::class])]
    private $formasi_detail_id;

    #[Column(["type" => "string", "foreign" => ParticipantUkom::class])]
    private $participant_id;

    #[Column(["type" => "string", "foreign" => UkomGrade::class])]
    private $ukom_grade_id;

    protected $fillable = [
        'id',
        'formasi_detail_id',
        'participant_id',
        'ukom_grade_id',
    ];

    public function __construct()
    {
        $this->fillable = array_merge($this->fillable, parent::getFillable());
    }

    public function formasiDetail()
    {
        return $this->belongsTo(FormasiDetail::class, 'formasi_detail_id', 'id');
    }

    public function participant()
    {
        return $this->belongsTo(ParticipantUkom::class, 'participant_id', 'id');
    }

    public function ukomGrade()
    {
        return $this->belongsTo(UkomGrade::class, 'ukom_grade_id', 'id');
    }
}