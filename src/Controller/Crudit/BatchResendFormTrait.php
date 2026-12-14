<?php

declare(strict_types=1);

namespace Lle\HermesBundle\Controller\Crudit;

use Lle\HermesBundle\Form\Type\BatchResendType;
use Symfony\Component\HttpFoundation\Request;

trait BatchResendFormTrait
{
    /**
     * The selection of a batch resend, read from the POSTed form (see BatchResendType).
     *
     * @return array{ids: array<string>, allPage: bool}|null null when the form is not submitted or its CSRF token is
     *                                                       not valid
     */
    protected function readBatchResendForm(Request $request): ?array
    {
        $form = $this->createForm(BatchResendType::class);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return null;
        }

        /** @var array{ids?: ?string, all_page?: ?string} $data */
        $data = $form->getData() ?? [];

        return [
            'ids' => array_values(array_filter(explode(',', (string)($data['ids'] ?? '')))),
            'allPage' => ($data['all_page'] ?? '0') === '1',
        ];
    }
}
