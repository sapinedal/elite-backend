<?php

namespace App\Http\Modules\CuentasCobro\Models;

use App\Http\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;

class CuentaCobroHistory extends Model
{
    protected $table = 'cuentas_cobro_history';

    public const UPDATED_AT = null;

    public const ACTION_RADICADA = 'radicada';
    public const ACTION_APROBADO = 'aprobado';
    public const ACTION_DEVUELTO = 'devuelto';
    public const ACTION_REENVIADA = 'reenviada';
    public const ACTION_SIN_MULTIFOX = 'sin_multifox';   // Paula decidió que no requiere Multifox: pasa a la aprobación de Contabilidad
    public const ACTION_REQUIERE_MULTIFOX = 'requiere_multifox'; // Paula decidió que requiere Multifox
    public const ACTION_MULTIFOX = 'multifox';           // Cargada en Multifox: pasa a la aprobación de Contabilidad
    public const ACTION_DOCUMENTO = 'documento'; // Cuenta directa: cargue ERP, factura o liquidación ERP
    public const ACTION_DOCUMENTO_ELIMINADO = 'documento_eliminado'; // Factura (y liquidación) quitada por error
    public const ACTION_CONTABILIDAD_APROBADA = 'contabilidad_aprobada'; // Aprobada por Contabilidad: pasa al cuadro de pagos
    public const ACTION_CONTABILIDAD_DEVUELTA = 'contabilidad_devuelta'; // Devuelta (liquidación ERP, quien la radicó o Multifox)
    public const ACTION_FLUJO_INDIRECTO = 'flujo_indirecto'; // Pasó del cargue ERP a Contabilidad al marcar su frente como indirecto
    public const ACTION_ELIMINADA = 'eliminada'; // Cuenta de cobro eliminada por error

    protected $fillable = [
        'cuenta_cobro_id',
        'stage',
        'action',
        'comment',
        'file_name',
        'user_id',
    ];

    public function cuenta()
    {
        return $this->belongsTo(CuentaCobro::class, 'cuenta_cobro_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
