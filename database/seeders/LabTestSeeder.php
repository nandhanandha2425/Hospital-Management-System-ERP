<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\LabTest;
use Illuminate\Database\Seeder;

/**
 * Lab test catalogue for every active branch. Idempotent (keyed by branch + code).
 *
 * IMPORTANT: the reference ranges and critical limits below are GENERIC ADULT
 * PLACEHOLDERS. The lab head must confirm every range (and the analyser /
 * method specific values) before real use. Not a clinical reference.
 *
 * Run: php artisan db:seed --class=LabTestSeeder
 */
class LabTestSeeder extends Seeder
{
    /**
     * code => [name, category, specimen, unit, ref_low, ref_high, critical_low, critical_high].
     * A null ref_low/ref_high means non-numeric (see TEXT_TESTS).
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: float, 5: float, 6: float|null, 7: float|null}>
     */
    public const NUMERIC = [
        'HB' => ['Haemoglobin', 'Haematology', 'Blood (EDTA)', 'g/dL', 13.0, 17.0, 7.0, 20.0],
        'TLC' => ['Total Leucocyte Count', 'Haematology', 'Blood (EDTA)', '/cumm', 4000, 11000, 2000, 30000],
        'PLT' => ['Platelet Count', 'Haematology', 'Blood (EDTA)', 'lakh/cumm', 1.5, 4.5, 0.2, 10.0],
        'RBC' => ['RBC Count', 'Haematology', 'Blood (EDTA)', 'million/cumm', 4.5, 5.9, 2.0, 8.0],
        'PCV' => ['Packed Cell Volume (Haematocrit)', 'Haematology', 'Blood (EDTA)', '%', 40.0, 52.0, 20.0, 60.0],
        'MCV' => ['Mean Corpuscular Volume', 'Haematology', 'Blood (EDTA)', 'fL', 80.0, 100.0, null, null],
        'MCH' => ['Mean Corpuscular Haemoglobin', 'Haematology', 'Blood (EDTA)', 'pg', 27.0, 33.0, null, null],
        'MCHC' => ['Mean Corpuscular Hb Concentration', 'Haematology', 'Blood (EDTA)', 'g/dL', 32.0, 36.0, null, null],
        'ESR' => ['Erythrocyte Sedimentation Rate', 'Haematology', 'Blood (EDTA)', 'mm/hr', 0.0, 20.0, null, null],
        'NEUT' => ['Neutrophils', 'Haematology', 'Blood (EDTA)', '%', 40.0, 75.0, null, null],
        'LYMPH' => ['Lymphocytes', 'Haematology', 'Blood (EDTA)', '%', 20.0, 45.0, null, null],
        'EOS' => ['Eosinophils', 'Haematology', 'Blood (EDTA)', '%', 1.0, 6.0, null, null],
        'FBS' => ['Glucose, Fasting', 'Biochemistry', 'Serum / Plasma (fluoride)', 'mg/dL', 70.0, 100.0, 40.0, 400.0],
        'RBS' => ['Glucose, Random', 'Biochemistry', 'Serum / Plasma (fluoride)', 'mg/dL', 70.0, 140.0, 40.0, 450.0],
        'PPBS' => ['Glucose, Post Prandial (2 hr)', 'Biochemistry', 'Serum / Plasma (fluoride)', 'mg/dL', 70.0, 140.0, 40.0, 450.0],
        'HBA1C' => ['HbA1c', 'Biochemistry', 'Blood (EDTA)', '%', 4.0, 5.6, null, 14.0],
        'UREA' => ['Blood Urea', 'Biochemistry', 'Serum', 'mg/dL', 15.0, 40.0, null, 200.0],
        'CREAT' => ['Serum Creatinine', 'Biochemistry', 'Serum', 'mg/dL', 0.6, 1.3, null, 8.0],
        'URICACID' => ['Serum Uric Acid', 'Biochemistry', 'Serum', 'mg/dL', 3.5, 7.2, null, 13.0],
        'NA' => ['Sodium', 'Biochemistry', 'Serum', 'mmol/L', 135.0, 145.0, 120.0, 160.0],
        'K' => ['Potassium', 'Biochemistry', 'Serum', 'mmol/L', 3.5, 5.0, 2.5, 6.5],
        'CA' => ['Calcium, Total', 'Biochemistry', 'Serum', 'mg/dL', 8.5, 10.5, 6.5, 13.0],
        'TBIL' => ['Bilirubin, Total', 'Liver Function', 'Serum', 'mg/dL', 0.2, 1.2, null, 15.0],
        'DBIL' => ['Bilirubin, Direct', 'Liver Function', 'Serum', 'mg/dL', 0.0, 0.3, null, null],
        'SGOT' => ['SGOT (AST)', 'Liver Function', 'Serum', 'U/L', 5.0, 40.0, null, 1000.0],
        'SGPT' => ['SGPT (ALT)', 'Liver Function', 'Serum', 'U/L', 5.0, 40.0, null, 1000.0],
        'ALP' => ['Alkaline Phosphatase', 'Liver Function', 'Serum', 'U/L', 40.0, 130.0, null, null],
        'TP' => ['Total Protein', 'Liver Function', 'Serum', 'g/dL', 6.0, 8.3, null, null],
        'ALB' => ['Albumin', 'Liver Function', 'Serum', 'g/dL', 3.5, 5.2, 1.5, null],
        'CHOL' => ['Cholesterol, Total', 'Lipid Profile', 'Serum', 'mg/dL', 125.0, 200.0, null, null],
        'TG' => ['Triglycerides', 'Lipid Profile', 'Serum', 'mg/dL', 40.0, 150.0, null, 1000.0],
        'HDL' => ['HDL Cholesterol', 'Lipid Profile', 'Serum', 'mg/dL', 40.0, 60.0, null, null],
        'LDL' => ['LDL Cholesterol', 'Lipid Profile', 'Serum', 'mg/dL', 50.0, 100.0, null, null],
        'TSH' => ['TSH', 'Thyroid', 'Serum', 'mIU/L', 0.4, 4.2, 0.01, 50.0],
        'T3' => ['Total T3', 'Thyroid', 'Serum', 'ng/dL', 80.0, 200.0, null, null],
        'T4' => ['Total T4', 'Thyroid', 'Serum', 'ug/dL', 5.1, 14.1, null, null],
        'CRP' => ['C-Reactive Protein', 'Immunology', 'Serum', 'mg/L', 0.0, 6.0, null, null],
    ];

    /**
     * Non-numeric tests: code => [name, category, specimen, ref_text].
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public const TEXT_TESTS = [
        'URINE-COLOUR' => ['Urine Colour', 'Urine Routine', 'Urine', 'Pale yellow'],
        'URINE-ALB' => ['Urine Albumin', 'Urine Routine', 'Urine', 'Nil'],
        'URINE-SUGAR' => ['Urine Sugar', 'Urine Routine', 'Urine', 'Nil'],
        'URINE-PUS' => ['Urine Pus Cells', 'Urine Routine', 'Urine', '0 - 5 /HPF'],
        'MP-RAPID' => ['Malaria Rapid Antigen Test', 'Serology', 'Blood (EDTA)', 'Negative'],
        'DENGUE-NS1' => ['Dengue NS1 Antigen (Rapid)', 'Serology', 'Serum', 'Negative'],
        'DENGUE-IGM' => ['Dengue IgM Antibody (Rapid)', 'Serology', 'Serum', 'Negative'],
    ];

    public function run(): void
    {
        $this->call(BranchSeeder::class);

        foreach (Branch::query()->where('is_active', true)->get() as $branch) {
            foreach (self::NUMERIC as $code => [$name, $category, $specimen, $unit, $low, $high, $critLow, $critHigh]) {
                LabTest::acrossBranches()->updateOrCreate(
                    ['branch_id' => $branch->id, 'code' => $code],
                    [
                        'name' => $name, 'category' => $category, 'specimen' => $specimen, 'unit' => $unit,
                        'ref_low' => $low, 'ref_high' => $high, 'ref_text' => null,
                        'critical_low' => $critLow, 'critical_high' => $critHigh,
                        'is_numeric' => true, 'is_active' => true,
                    ],
                );
            }

            foreach (self::TEXT_TESTS as $code => [$name, $category, $specimen, $refText]) {
                LabTest::acrossBranches()->updateOrCreate(
                    ['branch_id' => $branch->id, 'code' => $code],
                    [
                        'name' => $name, 'category' => $category, 'specimen' => $specimen, 'unit' => null,
                        'ref_low' => null, 'ref_high' => null, 'ref_text' => $refText,
                        'critical_low' => null, 'critical_high' => null,
                        'is_numeric' => false, 'is_active' => true,
                    ],
                );
            }
        }
    }
}
