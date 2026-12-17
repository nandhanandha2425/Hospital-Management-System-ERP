<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Medicine;
use Illuminate\Database\Seeder;

/**
 * Common medicine catalogue for every active branch. Idempotent (keyed by
 * branch + name + strength + form). A prescribing aid only: no stock, batches
 * or prices (Phase 3). Names are generic catalogue entries, not endorsements.
 *
 * Run: php artisan db:seed --class=MedicineSeeder
 */
class MedicineSeeder extends Seeder
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> name, generic, strength, form */
    public const CATALOGUE = [
        ['Paracetamol', 'Paracetamol', '500 mg', 'tablet'],
        ['Paracetamol', 'Paracetamol', '650 mg', 'tablet'],
        ['Paracetamol', 'Paracetamol', '120 mg/5 ml', 'syrup'],
        ['Ibuprofen', 'Ibuprofen', '400 mg', 'tablet'],
        ['Diclofenac', 'Diclofenac sodium', '50 mg', 'tablet'],
        ['Aceclofenac + Paracetamol', 'Aceclofenac + Paracetamol', '100 mg + 325 mg', 'tablet'],
        ['Amoxicillin', 'Amoxicillin', '500 mg', 'capsule'],
        ['Amoxicillin + Clavulanic acid', 'Amoxicillin + Clavulanic acid', '625 mg', 'tablet'],
        ['Azithromycin', 'Azithromycin', '500 mg', 'tablet'],
        ['Cefixime', 'Cefixime', '200 mg', 'tablet'],
        ['Cefixime', 'Cefixime', '50 mg/5 ml', 'syrup'],
        ['Ciprofloxacin', 'Ciprofloxacin', '500 mg', 'tablet'],
        ['Doxycycline', 'Doxycycline', '100 mg', 'capsule'],
        ['Metronidazole', 'Metronidazole', '400 mg', 'tablet'],
        ['Cefuroxime', 'Cefuroxime axetil', '500 mg', 'tablet'],
        ['Ceftriaxone', 'Ceftriaxone', '1 g', 'injection'],
        ['Pantoprazole', 'Pantoprazole', '40 mg', 'tablet'],
        ['Omeprazole', 'Omeprazole', '20 mg', 'capsule'],
        ['Rabeprazole + Domperidone', 'Rabeprazole + Domperidone', '20 mg + 30 mg', 'capsule'],
        ['Ranitidine', 'Ranitidine', '150 mg', 'tablet'],
        ['Aluminium hydroxide + Magnesium hydroxide', 'Aluminium hydroxide + Magnesium hydroxide', '200 mg + 200 mg per 5 ml', 'syrup'],
        ['Ondansetron', 'Ondansetron', '4 mg', 'tablet'],
        ['Domperidone', 'Domperidone', '10 mg', 'tablet'],
        ['Cetirizine', 'Cetirizine', '10 mg', 'tablet'],
        ['Levocetirizine', 'Levocetirizine', '5 mg', 'tablet'],
        ['Chlorpheniramine', 'Chlorpheniramine maleate', '4 mg', 'tablet'],
        ['Fexofenadine', 'Fexofenadine', '120 mg', 'tablet'],
        ['Montelukast + Levocetirizine', 'Montelukast + Levocetirizine', '10 mg + 5 mg', 'tablet'],
        ['Cetirizine', 'Cetirizine', '5 mg/5 ml', 'syrup'],
        ['Metformin', 'Metformin', '500 mg', 'tablet'],
        ['Metformin', 'Metformin', '1000 mg', 'tablet'],
        ['Glimepiride', 'Glimepiride', '1 mg', 'tablet'],
        ['Glimepiride', 'Glimepiride', '2 mg', 'tablet'],
        ['Gliclazide', 'Gliclazide', '80 mg', 'tablet'],
        ['Sitagliptin', 'Sitagliptin', '50 mg', 'tablet'],
        ['Insulin human (regular)', 'Insulin human', '40 IU/ml', 'injection'],
        ['Amlodipine', 'Amlodipine', '5 mg', 'tablet'],
        ['Telmisartan', 'Telmisartan', '40 mg', 'tablet'],
        ['Losartan', 'Losartan potassium', '50 mg', 'tablet'],
        ['Atenolol', 'Atenolol', '50 mg', 'tablet'],
        ['Metoprolol', 'Metoprolol succinate', '50 mg', 'tablet'],
        ['Enalapril', 'Enalapril maleate', '5 mg', 'tablet'],
        ['Hydrochlorothiazide', 'Hydrochlorothiazide', '12.5 mg', 'tablet'],
        ['Atorvastatin', 'Atorvastatin', '10 mg', 'tablet'],
        ['Atorvastatin', 'Atorvastatin', '20 mg', 'tablet'],
        ['Vitamin D3', 'Cholecalciferol', '60000 IU', 'capsule'],
        ['Vitamin B-complex', 'Vitamin B-complex', 'NA', 'tablet'],
        ['Folic acid', 'Folic acid', '5 mg', 'tablet'],
        ['Ferrous ascorbate + Folic acid', 'Ferrous ascorbate + Folic acid', '100 mg + 1.5 mg', 'tablet'],
        ['Calcium + Vitamin D3', 'Calcium carbonate + Cholecalciferol', '500 mg + 250 IU', 'tablet'],
        ['Vitamin C', 'Ascorbic acid', '500 mg', 'tablet'],
        ['Zinc sulphate', 'Zinc sulphate', '20 mg', 'tablet'],
        ['Oral rehydration salts', 'Oral rehydration salts', '21 g sachet', 'powder'],
        ['Ambroxol + Guaifenesin', 'Ambroxol + Guaifenesin', '30 mg + 50 mg per 5 ml', 'syrup'],
        ['Dextromethorphan cough syrup', 'Dextromethorphan + Chlorpheniramine', '10 mg + 2 mg per 5 ml', 'syrup'],
        ['Lactulose', 'Lactulose', '10 g/15 ml', 'syrup'],
        ['Salbutamol', 'Salbutamol', '2 mg/5 ml', 'syrup'],
        ['Povidone-iodine', 'Povidone-iodine', '5% w/v', 'ointment'],
        ['Clotrimazole', 'Clotrimazole', '1% w/w', 'cream'],
        ['Mupirocin', 'Mupirocin', '2% w/w', 'ointment'],
        ['Diclofenac gel', 'Diclofenac diethylamine', '1% w/w', 'gel'],
        ['Calamine lotion', 'Calamine', '8% w/v', 'lotion'],
        ['Betamethasone', 'Betamethasone valerate', '0.1% w/w', 'cream'],
        ['Ofloxacin eye drops', 'Ofloxacin', '0.3% w/v', 'eye drops'],
    ];

    public function run(): void
    {
        $this->call(BranchSeeder::class);

        foreach (Branch::query()->where('is_active', true)->get() as $branch) {
            foreach (self::CATALOGUE as [$name, $generic, $strength, $form]) {
                Medicine::acrossBranches()->updateOrCreate(
                    ['branch_id' => $branch->id, 'name' => $name, 'strength' => $strength, 'form' => $form],
                    ['generic_name' => $generic, 'is_active' => true],
                );
            }
        }
    }
}
