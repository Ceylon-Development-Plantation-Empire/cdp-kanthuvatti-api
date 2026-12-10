<?php

namespace Database\Seeders;

use App\Models\Country;
use App\Models\Province;
use App\Models\Territory\District;
use Illuminate\Database\Seeder;

class TamilNaduSeeder extends Seeder
{
    /**
     * Seed India -> Tamil Nadu and all 38 districts.
     */
    public function run(): void
    {
        $india = Country::updateOrCreate(
            ['code' => 'IN'],
            ['name' => 'India', 'is_active' => true],
        );

        $tamilNadu = Province::updateOrCreate(
            ['code' => 'TN', 'country_id' => $india->id],
            ['name' => 'Tamil Nadu', 'is_active' => true],
        );

        $districts = [
            ['610', 'Ariyalur', 'அரியலூர்'],
            ['730', 'Chengalpattu', 'செங்கல்பட்டு'],
            ['603', 'Chennai', 'சென்னை'],
            ['632', 'Coimbatore', 'கோயம்புத்தூர்'],
            ['617', 'Cuddalore', 'கடலூர்'],
            ['630', 'Dharmapuri', 'தர்மபுரி'],
            ['612', 'Dindigul', 'திண்டுக்கல்'],
            ['635', 'Erode', 'ஈரோடு'],
            ['729', 'Kallakurichi', 'கள்ளக்குறிச்சி'],
            ['604', 'Kancheepuram', 'காஞ்சிபுரம்'],
            ['629', 'Kanniyakumari', 'கன்னியாகுமரி'],
            ['613', 'Karur', 'கரூர்'],
            ['631', 'Krishnagiri', 'கிருஷ்ணகிரி'],
            ['623', 'Madurai', 'மதுரை'],
            ['736', 'Mayiladuthurai', 'மயிலாடுதுறை'],
            ['618', 'Nagapattinam', 'நாகப்பட்டினம்'],
            ['609', 'Namakkal', 'நாமக்கல்'],
            ['636', 'Perambalur', 'பெரம்பலூர்'],
            ['621', 'Pudukkottai', 'புதுக்கோட்டை'],
            ['626', 'Ramanathapuram', 'இராமநாதபுரம்'],
            ['731', 'Ranipet', 'இராணிப்பேட்டை'],
            ['608', 'Salem', 'சேலம்'],
            ['622', 'Sivaganga', 'சிவகங்கை'],
            ['733', 'Tenkasi', 'தென்காசி'],
            ['620', 'Thanjavur', 'தஞ்சாவூர்'],
            ['624', 'Theni', 'தேனி'],
            ['634', 'The Nilgiris', 'நீலகிரி'],
            ['627', 'Thoothukudi', 'தூத்துக்குடி'],
            ['614', 'Tiruchirappalli', 'திருச்சிராப்பள்ளி'],
            ['628', 'Tirunelveli', 'திருநெல்வேலி'],
            ['732', 'Tirupathur', 'திருப்பத்தூர்'],
            ['633', 'Tiruppur', 'திருப்பூர்'],
            ['602', 'Tiruvallur', 'திருவள்ளூர்'],
            ['606', 'Tiruvannamalai', 'திருவண்ணாமலை'],
            ['619', 'Tiruvarur', 'திருவாரூர்'],
            ['605', 'Vellore', 'வேலூர்'],
            ['607', 'Viluppuram', 'விழுப்புரம்'],
            ['625', 'Virudhunagar', 'விருதுநகர்'],
        ];

        foreach ($districts as [$lgd, $nameEn, $nameTa]) {
            District::updateOrCreate(
                ['lgd_code' => $lgd],
                [
                    'province_id' => $tamilNadu->id,
                    'name_en' => $nameEn,
                    'name_ta' => $nameTa,
                    'is_active' => true,
                ],
            );
        }
    }
}
