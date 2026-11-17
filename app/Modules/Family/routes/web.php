<?php

use App\Modules\Family\Http\Controllers\DashboardController;
use App\Modules\Family\Http\Controllers\FamilyController;
use App\Modules\Family\Http\Controllers\HouseholdController;
use App\Modules\Family\Http\Controllers\InvitationController;
use Illuminate\Support\Facades\Route;

// Tautan undangan bisa dibuka tamu (dialihkan masuk dulu bila ingin menerima).
Route::get('/invitations/{token}', [InvitationController::class, 'show'])->middleware('throttle:30,1')->name('invitations.show');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/invitations/{token}/accept', [InvitationController::class, 'accept'])->middleware('throttle:10,1')->name('invitations.accept');

    Route::get('/households/create', [HouseholdController::class, 'create'])->name('households.create');
    Route::post('/households', [HouseholdController::class, 'store'])->name('households.store');
    Route::post('/households/switch', [HouseholdController::class, 'switch'])->name('households.switch');

    Route::get('/', DashboardController::class)->name('dashboard');
});

Route::middleware('household')->group(function () {
    Route::get('/household', [HouseholdController::class, 'show'])->name('household.show');
    Route::get('/household/edit', [HouseholdController::class, 'edit'])->name('household.edit');
    Route::put('/household', [HouseholdController::class, 'update'])->name('household.update');
    Route::put('/household/members/{member}/role', [HouseholdController::class, 'changeRole'])->name('household.members.role');
    Route::delete('/household/members/{member}', [HouseholdController::class, 'removeMember'])->name('household.members.remove');
    Route::post('/household/invitations', [HouseholdController::class, 'invite'])->name('household.invitations.store');
    Route::post('/household/invitations/{invitation}/approve', [HouseholdController::class, 'approveInvitation'])->name('household.invitations.approve');
    Route::post('/household/invitations/{invitation}/reject', [HouseholdController::class, 'rejectInvitation'])->name('household.invitations.reject');
    Route::delete('/household/invitations/{invitation}', [HouseholdController::class, 'revokeInvitation'])->name('household.invitations.revoke');
    Route::post('/household/children', [HouseholdController::class, 'createChild'])->name('household.children.store');

    Route::get('/family', [FamilyController::class, 'index'])->name('family.index');
    Route::get('/family/persons/create', [FamilyController::class, 'create'])->name('family.persons.create');
    Route::post('/family/persons', [FamilyController::class, 'store'])->name('family.persons.store');
    Route::get('/family/persons/{person}', [FamilyController::class, 'show'])->name('family.persons.show')->whereUuid('person');
    Route::get('/family/persons/{person}/edit', [FamilyController::class, 'edit'])->name('family.persons.edit');
    Route::put('/family/persons/{person}', [FamilyController::class, 'update'])->name('family.persons.update');
    Route::get('/family/tree/{person?}', [FamilyController::class, 'tree'])->name('family.tree');
    Route::get('/family/relationships/create', [FamilyController::class, 'relationshipForm'])->name('family.relationships.create');
    Route::post('/family/relationships', [FamilyController::class, 'storeRelationship'])->name('family.relationships.store');
    Route::post('/family/relationships/{relationship}/end', [FamilyController::class, 'endRelationship'])->name('family.relationships.end');
    Route::post('/family/relationships/{relationship}/confirm', [FamilyController::class, 'confirmRelationship'])->name('family.relationships.confirm');
    Route::post('/family/relationships/{relationship}/dispute', [FamilyController::class, 'disputeRelationship'])->name('family.relationships.dispute');
    Route::delete('/family/relationships/{relationship}', [FamilyController::class, 'deleteRelationship'])->name('family.relationships.delete');
});
