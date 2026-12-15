<?php

use App\Services\Patients\MobileNumber;
use App\Services\Patients\PatientNameNormalizer;

// Synthetic names only.

it('normalizes case, honorifics, punctuation, spaces and initials', function (string $input, string $expected) {
    expect(app(PatientNameNormalizer::class)->normalize($input))->toBe($expected);
})->with([
    ['  Ramesh   SHARMA ', 'ramesh sharma'],
    ['Mr. Ramesh Sharma', 'ramesh sharma'],
    ['Dr Smt. Lakshmi Iyer', 'lakshmi iyer'],
    ['Shri R.K. Sharma', 'sharma k r'],
    ['K. R. Sharma', 'sharma k r'],
    ['Sharma K R', 'sharma k r'],
    ['R.K.Sharma', 'sharma k r'],
    ["D'Souza, Anita", 'souza anita d'],
    ['Kumari Priya', 'priya'],
    ['Priya Kumari', 'priya kumari'],
    ['Mrs', 'mrs'],
    ['Ánita Désai', 'anita desai'],
    ['Ravi-Kumar 2nd', 'ravi kumar nd'],
]);

it('gives the same phonetic key to Indian spelling variants', function (string $a, string $b) {
    $n = app(PatientNameNormalizer::class);
    expect($n->phonetic($a))->toBe($n->phonetic($b))->not->toBe('');
})->with([
    ['Verma', 'Varma'],
    ['Mohammed', 'Muhammad'],
    ['Mohd Irfan', 'Mohammed Irfan'],
    ['Mohamed', 'Muhammed'],
    ['Sharma', 'Sarma'],
    ['Krishna', 'Krushna'],
    ['Thakur', 'Takur'],
    ['Siddharth', 'Sidharth'],
    ['Bhavna', 'Bhawna'],
    ['Phani', 'Fani'],
    ['Vishwanath', 'Viswanath'],
    ['Lakshmi', 'Laxmi'],
    ['Geeta', 'Gita'],
    ['Geetha', 'Gita'],
    ['Pooja', 'Puja'],
    ['Vijay', 'Vijai'],
    ['Chhaya', 'Chaya'],
    ['Dharmendra', 'Darmendra'],
    ['Joseph', 'Josef'],
    ['Ishaan', 'Eshan'],
    ['Aishwarya', 'Ashwarya'],
    ['Zubair', 'Jubair'],
    ['Ramesh Sharma', 'Sharma Ramesh'],
    ['Mr. Suresh Varma', 'suresh  verma'],
    ['Abhishek', 'Abishek'],
    ['Khushboo', 'Kushbu'],
    ['Ghanshyam', 'Ganshyam'],
    ['Singh', 'Sing'],
]);

it('keeps different names apart', function (string $a, string $b) {
    $n = app(PatientNameNormalizer::class);
    expect($n->phonetic($a))->not->toBe($n->phonetic($b));
})->with([
    ['Sharma', 'Verma'],
    ['Ramesh', 'Rakesh'],
    ['Ramesh', 'Suresh'],
    ['Anil', 'Amit'],
    ['Anil', 'Sunil'],
    ['Priya', 'Preeti'],
    ['Sunita', 'Sunil'],
    ['Deepak', 'Dinesh'],
    ['Mohan', 'Madan'],
    ['Rahul', 'Ravi'],
    ['Asha', 'Usha'],
    ['Kumar', 'Kamal'],
    ['Arun', 'Varun'],
    ['Neha', 'Nisha'],
    ['Gupta', 'Gopal'],
    ['Nair', 'Naidu'],
    ['Pillai', 'Patel'],
    ['Ravi', 'Ravindra'],
    ['Ramesh Sharma', 'Ramesh Verma'],
    ['Lakshmi Iyer', 'Lakshmi Nair'],
    ['Meera', 'Mira Das'],
    ['Kavya', 'Divya'],
]);

it('normalizes and masks Indian mobile numbers', function (string $input, ?string $expected) {
    expect(MobileNumber::normalize($input))->toBe($expected);
})->with([
    ['9876543210', '9876543210'],
    ['+91 98765 43210', '9876543210'],
    ['+919876543210', '9876543210'],
    ['919876543210', '9876543210'],
    ['09876543210', '9876543210'],
    ['98765-43210', '9876543210'],
    ['6000000001', '6000000001'],
    ['5876543210', null],
    ['987654321', null],
    ['98765432101', null],
    ['+1 9876543210', null],
    ['98765abcde', null],
    ['', null],
]);

it('masks as first two and last four digits', function () {
    expect(MobileNumber::mask('9876540142'))->toBe('98XXXX0142');
});
