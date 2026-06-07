<?php

namespace Tests\Feature\ImportContacts;

use App\Models\Account;
use App\Models\Contact;
use App\Models\ContactInformationType;
use App\Models\User;
use App\Models\Vault;
use Laravel\Sanctum\Sanctum;

trait InteractsWithImports
{
    protected Account $account;

    protected User $user;

    protected Vault $vault;

    /**
     * Create an account + user + vault, give the user MANAGE permission on the
     * vault (Monica requires a self-contact on the pivot), and authenticate.
     */
    protected function signInWithVault(): void
    {
        $this->account = Account::factory()->create();
        $this->user = User::factory()->create(['account_id' => $this->account->id]);
        $this->vault = Vault::factory()->create(['account_id' => $this->account->id]);

        $selfContact = Contact::factory()->create(['vault_id' => $this->vault->id]);

        $this->vault->users()->attach($this->user->id, [
            'permission' => Vault::PERMISSION_MANAGE,
            'contact_id' => $selfContact->id,
        ]);

        Sanctum::actingAs($this->user, ['*']);
    }

    /**
     * Seed the email + phone contact information types so imported emails/phones
     * can be attached.
     */
    protected function seedContactInformationTypes(): void
    {
        foreach (['email', 'phone'] as $type) {
            ContactInformationType::factory()->create([
                'account_id' => $this->account->id,
                'type' => $type,
            ]);
        }
    }

    protected function csv(string $content): string
    {
        return ltrim($content, "\n");
    }
}
