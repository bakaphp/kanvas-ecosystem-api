<?php

declare(strict_types=1);

namespace Tests\Souk\Payments;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kanvas\Apps\Models\Apps;
use Kanvas\Payments\Models\PaymentMethods;
use Kanvas\Users\Models\Users;
use Tests\TestCase;

final class PaymentMethodOwnershipTest extends TestCase
{
    use DatabaseTransactions;

    public function testAUserCannotDeleteACardOfAnotherUserInTheSameCompany(): void
    {
        $card = $this->cardOf(Users::factory()->create());

        $this->graphQL('mutation ($id: ID!) { deletePaymentMethod(id: $id) }', ['id' => $card->getId()])
            ->assertGraphQLErrorMessage('Payment method not found');

        $this->assertSame(0, (int) $card->refresh()->getRawOriginal('is_deleted'));
    }

    public function testAUserCannotUpdateOrActivateACardOfAnotherUser(): void
    {
        $card = $this->cardOf(Users::factory()->create());

        $this->graphQL(
            'mutation ($id: ID!, $input: PaymentMethodUpdateInput!) { updatePaymentMethod(id: $id, input: $input) { id } }',
            ['id' => $card->getId(), 'input' => ['number' => '4111111111111111', 'expiration_date' => '12/29']]
        )->assertGraphQLErrorMessage('Payment method not found');

        $this->graphQL(
            'mutation ($id: ID!) { activatePaymentMethod(id: $id, activation_code: "123456") { id } }',
            ['id' => $card->getId()]
        )->assertGraphQLErrorMessage('Payment method not found');
    }

    public function testAUserCanDeleteTheirOwnCard(): void
    {
        $card = $this->cardOf(auth()->user());

        $this->graphQL('mutation ($id: ID!) { deletePaymentMethod(id: $id) }', ['id' => $card->getId()])
            ->assertJsonPath('data.deletePaymentMethod', true);
    }

    private function cardOf(Users $owner): PaymentMethods
    {
        $card = new PaymentMethods();
        $card->apps_id = app(Apps::class)->getId();
        $card->companies_id = auth()->user()->getCurrentCompany()->getId();
        $card->users_id = $owner->getId();
        $card->payment_ending_numbers = '0050';
        $card->payment_methods_brand = 'visa';
        $card->expiration_date = '12/29';
        $card->save();

        return $card;
    }
}
