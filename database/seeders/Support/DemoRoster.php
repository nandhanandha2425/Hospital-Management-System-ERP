<?php

namespace Database\Seeders\Support;

/**
 * The fixed roster of 60 SYNTHETIC patients used by Phase1DemoSeeder.
 *
 * Every name is invented. Mobiles are drawn from the fake 90000 00000 to
 * 90000 99999 range only. Roster position N becomes UHID BR1-(N+1) on a fresh
 * database, so the duplicate pairs below can be documented by UHID.
 *
 * Keys per row: name, gender (male|female|other), dob (Y-m-d) or age (approx,
 * when dob is unknown), optional guardian [name, relation] for minors, and
 * optional share (roster index whose mobile this row reuses).
 */
final class DemoRoster
{
    public const MOBILE_MIN = '9000000000';

    public const MOBILE_MAX = '9000099999';

    /**
     * Near-duplicates: same person registered twice with spelling variants.
     * Same DOB and gender, same mobile, different normalised name, so the
     * duplicate warning can be shown. Keys are demo labels, values are roster indices.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    public const SPELLING_PAIRS = [
        'verma-varma' => [0, 1],
        'mohammed-muhammad' => [2, 3],
        'chandrasekar-chandrasekaran' => [4, 5],
    ];

    /**
     * Family members sharing one mobile number with different names. Not
     * duplicates: the warning must NOT fire on a shared mobile alone.
     *
     * @var array<string, array{0: int, 1: int}>
     */
    public const FAMILY_PAIRS = [
        'patel-spouses' => [6, 7],
        'nair-father-daughter' => [8, 9],
    ];

    /**
     * Roster positions 10 to 59 are the patients used for today's OPD. Pairs
     * above (0 to 9) are kept out of today's queue so the duplicate demo stays clear.
     *
     * @return list<array{name: string, gender: string, dob?: string|null, age?: int, region: string, guardian?: array{0: string, 1: string}, share?: int}>
     */
    public static function patients(): array
    {
        return [
            // Spelling-variant and family pairs (0 to 9)
            ['name' => 'Sunita Verma', 'gender' => 'female', 'dob' => '1984-06-12', 'region' => 'North'],
            ['name' => 'Sunita Varma', 'gender' => 'female', 'dob' => '1984-06-12', 'region' => 'North', 'share' => 0],
            ['name' => 'Mohammed Irfan Khan', 'gender' => 'male', 'dob' => '1990-02-03', 'region' => 'North'],
            ['name' => 'Muhammad Irfan Khan', 'gender' => 'male', 'dob' => '1990-02-03', 'region' => 'North', 'share' => 2],
            ['name' => 'Deepak Chandrasekar', 'gender' => 'male', 'dob' => '1979-09-21', 'region' => 'South'],
            ['name' => 'Deepak Chandrasekaran', 'gender' => 'male', 'dob' => '1979-09-21', 'region' => 'South', 'share' => 4],
            ['name' => 'Rajesh Patel', 'gender' => 'male', 'dob' => '1981-04-07', 'region' => 'West'],
            ['name' => 'Nisha Patel', 'gender' => 'female', 'dob' => '1984-11-30', 'region' => 'West', 'share' => 6],
            ['name' => 'Mahesh Nair', 'gender' => 'male', 'dob' => '1972-05-16', 'region' => 'South'],
            ['name' => 'Kiran Nair', 'gender' => 'female', 'dob' => '2014-10-02', 'region' => 'South', 'guardian' => ['Mahesh Nair', 'father'], 'share' => 8],

            // Today's OPD pool (10 to 59)
            ['name' => 'Harpreet Singh Bedi', 'gender' => 'male', 'dob' => '1968-01-25', 'region' => 'North'],
            ['name' => 'Gurleen Kaur', 'gender' => 'female', 'dob' => '1995-07-19', 'region' => 'North'],
            ['name' => 'Amandeep Sandhu', 'gender' => 'male', 'dob' => '2003-12-04', 'region' => 'North'],
            ['name' => 'Ritu Chauhan', 'gender' => 'female', 'dob' => '1988-03-30', 'region' => 'North'],
            ['name' => 'Vikram Malhotra', 'gender' => 'male', 'dob' => '1957-10-11', 'region' => 'North'],
            ['name' => 'Anjali Sharma', 'gender' => 'female', 'dob' => '1976-08-08', 'region' => 'North'],
            ['name' => 'Ankit Tyagi', 'gender' => 'male', 'dob' => '2016-05-22', 'region' => 'North', 'guardian' => ['Pooja Tyagi', 'mother']],
            ['name' => 'Sanjana Rawat', 'gender' => 'female', 'dob' => '2019-02-14', 'region' => 'North', 'guardian' => ['Dinesh Rawat', 'father']],
            ['name' => 'Mohd Shabbir Alam', 'gender' => 'male', 'dob' => '1962-11-03', 'region' => 'North'],
            ['name' => 'Pooja Bisht', 'gender' => 'female', 'dob' => '1999-04-17', 'region' => 'North'],
            ['name' => 'Lakshmi Narayanan', 'gender' => 'female', 'dob' => '1971-12-09', 'region' => 'South'],
            ['name' => 'Murugan Selvaraj', 'gender' => 'male', 'dob' => '1986-06-26', 'region' => 'South'],
            ['name' => 'Kavitha Subramaniam', 'gender' => 'female', 'dob' => '1992-09-01', 'region' => 'South'],
            ['name' => 'Arun Kumar Reddy', 'gender' => 'male', 'dob' => '1980-02-27', 'region' => 'South'],
            ['name' => 'Shreya Ramanathan', 'gender' => 'female', 'dob' => '2001-07-13', 'region' => 'South'],
            ['name' => 'Venkatesh Iyer', 'gender' => 'male', 'dob' => '1958-03-05', 'region' => 'South'],
            ['name' => 'Divya Menon', 'gender' => 'female', 'dob' => '1990-10-20', 'region' => 'South'],
            ['name' => 'Ramana Murthy', 'gender' => 'male', 'dob' => '1973-06-30', 'region' => 'South'],
            ['name' => 'Sowmya Krishnan', 'gender' => 'female', 'dob' => '1983-01-16', 'region' => 'South'],
            ['name' => 'Thomas Varghese', 'gender' => 'male', 'dob' => '1949-08-24', 'region' => 'South'],
            ['name' => 'Aswin Pillai', 'gender' => 'male', 'dob' => '2011-11-11', 'region' => 'South', 'guardian' => ['Revathi Pillai', 'mother']],
            ['name' => 'Bhavani Naidu', 'gender' => 'female', 'dob' => '1964-04-02', 'region' => 'South'],
            ['name' => 'Jagadeesh Gowda', 'gender' => 'male', 'dob' => '1998-05-15', 'region' => 'South'],
            ['name' => 'Keerthana Rao', 'gender' => 'female', 'dob' => '2012-06-07', 'region' => 'South', 'guardian' => ['Srinivas Rao', 'father']],
            ['name' => 'Narayana Swamy', 'gender' => 'male', 'age' => 81, 'region' => 'South'],
            ['name' => 'Sourav Banerjee', 'gender' => 'male', 'dob' => '1977-02-14', 'region' => 'East'],
            ['name' => 'Mitali Das', 'gender' => 'female', 'dob' => '1986-09-09', 'region' => 'East'],
            ['name' => 'Debasish Mohanty', 'gender' => 'male', 'dob' => '1961-07-28', 'region' => 'East'],
            ['name' => 'Sudipta Ghosh', 'gender' => 'female', 'dob' => '1994-03-12', 'region' => 'East'],
            ['name' => 'Ananya Chakraborty', 'gender' => 'female', 'dob' => '2018-10-05', 'region' => 'East', 'guardian' => ['Partha Chakraborty', 'father']],
            ['name' => 'Biswajit Sahoo', 'gender' => 'male', 'dob' => '1990-12-22', 'region' => 'East'],
            ['name' => 'Sanghamitra Roy', 'gender' => 'female', 'dob' => '1969-05-18', 'region' => 'East'],
            ['name' => 'Rupam Barua', 'gender' => 'male', 'dob' => '1984-08-01', 'region' => 'East'],
            ['name' => 'Mausumi Bora', 'gender' => 'female', 'dob' => '2002-01-30', 'region' => 'East'],
            ['name' => 'Tapan Kumar Dey', 'gender' => 'male', 'dob' => '1952-04-04', 'region' => 'East'],
            ['name' => 'Priyanka Hazarika', 'gender' => 'female', 'dob' => '1997-06-21', 'region' => 'East'],
            ['name' => 'Arindam Saha', 'gender' => 'male', 'dob' => '2015-03-08', 'region' => 'East', 'guardian' => ['Sumita Saha', 'mother']],
            ['name' => 'Kabita Devi', 'gender' => 'female', 'age' => 70, 'region' => 'East'],
            ['name' => 'Hiren Shah', 'gender' => 'male', 'dob' => '1981-11-06', 'region' => 'West'],
            ['name' => 'Bhavesh Thakkar', 'gender' => 'male', 'dob' => '1993-04-25', 'region' => 'West'],
            ['name' => 'Nisha Shah', 'gender' => 'female', 'dob' => '1989-07-07', 'region' => 'West'],
            ['name' => 'Pradnya Deshpande', 'gender' => 'female', 'dob' => '1976-12-13', 'region' => 'West'],
            ['name' => 'Sanjay Kulkarni', 'gender' => 'male', 'dob' => '1963-06-02', 'region' => 'West'],
            ['name' => 'Rutuja Pawar', 'gender' => 'female', 'dob' => '2000-03-19', 'region' => 'West'],
            ['name' => 'Yash Rathod', 'gender' => 'male', 'dob' => '2010-07-30', 'region' => 'West', 'guardian' => ['Nilesh Rathod', 'father']],
            ['name' => 'Jignesh Parmar', 'gender' => 'male', 'dob' => '1985-10-10', 'region' => 'West'],
            ['name' => 'Rekha Joshi', 'gender' => 'female', 'dob' => '1972-01-29', 'region' => 'West'],
            ['name' => 'Aditi Gaonkar', 'gender' => 'female', 'dob' => '1995-05-05', 'region' => 'West'],
            ['name' => 'Mukesh Chaudhary', 'gender' => 'male', 'dob' => '1948-09-17', 'region' => 'West'],
            ['name' => 'Shalini Pawar', 'gender' => 'female', 'dob' => '2021-12-01', 'region' => 'West', 'guardian' => ['Ketan Pawar', 'father']],
        ];
    }

    /** Fake mobile for roster position $index (shared when the row has a share). */
    public static function mobileFor(int $index): string
    {
        $row = self::patients()[$index];
        $source = $row['share'] ?? $index;

        return '90000'.sprintf('%05d', 10000 + $source + 1);
    }

    /** True when a mobile is inside the fake demo range. */
    public static function isDemoMobile(string $mobile): bool
    {
        return preg_match('/^90000\d{5}$/', $mobile) === 1
            && strcmp($mobile, self::MOBILE_MIN) >= 0
            && strcmp($mobile, self::MOBILE_MAX) <= 0;
    }
}
