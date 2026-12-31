<?php

declare(strict_types=1);

namespace ControleOnline\Service\ApiCatalog;

/** Endpoints of the panel, declared for the API catalog; their controllers check the company. */
final class MercadoLivreServiceApiCatalog extends MercadoLivreApiCatalog
{
    protected const RESOURCE = 'MercadoLivreCustomerService';
    protected const KEYWORDS = 'mercado livre pergunta mensagem reclamação devolução comprador';

    public function endpoints(): array
    {
        return [
            'GET ' . self::BASE . '/questions' => self::read(
                'Lists the pre-sale questions received by the seller (newest first by default), optionally by status (UNANSWERED = waiting for an answer), listing or buyer.',
                query: [
                    'status' => ['type' => 'string', 'enum' => ['ANSWERED', 'BANNED', 'CLOSED_UNANSWERED', 'DELETED', 'DISABLED', 'UNANSWERED', 'UNDER_REVIEW']],
                    'item_id' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]+$', 'description' => 'Mercado Livre item id, e.g. MLB1234567890.'],
                    'from_user_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Buyer user id.'],
                    'sort' => ['type' => 'string', 'enum' => ['ASC', 'DESC']],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999],
                ],
            ),
            'GET ' . self::BASE . '/questions/{questionId}' => self::read(
                'Reads one question with its answer. Read it before POST /marketplace/integrations/mercadolivre/questions/{questionId}/answer.',
                params: [
                    'questionId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/questions/{questionId}/answer' => self::write(
                'Answers a pre-sale question. Only an UNANSWERED question accepts it. Reads the question before, sends, reads after and answers before/after (also logged without tokens).',
                fields: [
                    'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
                ],
                params: [
                    'questionId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'minLength' => 1],
                ],
                required: ['text'],
            ),
            'GET ' . self::BASE . '/question-blocklist' => self::read(
                'Lists the buyers blocked from asking questions.',
                query: [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 99999],
                ],
            ),
            'POST ' . self::BASE . '/question-blocklist' => self::write(
                'Blocks a buyer from asking questions on the seller listings. Refuses blocking oneself or an already blocked buyer. Reads the blocklist before and after and answers before/after (also logged).',
                fields: [
                    'user_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Buyer user id (from GET /marketplace/integrations/mercadolivre/questions).'],
                ],
                required: ['user_id'],
            ),
            'DELETE ' . self::BASE . '/question-blocklist/{userId}' => self::remove(
                'Removes a buyer from the questions blocklist; refuses a buyer that is not blocked. Answers before/after (also logged).',
                params: [
                    'userId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/messages/unread' => self::read(
                'Lists the post-sale conversations (pack_id) with unread buyer messages and the count of each.',
            ),
            'GET ' . self::BASE . '/messages/packs/{packId}' => self::read(
                'Reads the post-sale messages of a pack (use the order id when the order has no pack): who wrote (buyer/seller), text, moderation, conversation status and the 350-character limit. Does NOT mark the messages as read (mark_as_read=false).',
                query: [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9999],
                ],
                params: [
                    'packId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/messages/packs/{packId}' => self::write(
                'Answers the buyer of a pack in the post-sale chat. The seller never starts a conversation: it needs a buyer message first, and a blocked conversation is refused. Reads the conversation before and after and answers before/after (also logged). Read GET /marketplace/integrations/mercadolivre/messages/packs/{packId} first.',
                fields: [
                    'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 350],
                ],
                params: [
                    'packId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'minLength' => 1],
                ],
                required: ['text'],
            ),
            'GET ' . self::BASE . '/claims' => self::read(
                'Lists the claims (reclamações) of the seller as respondent, newest first, optionally by status (opened/closed), type, stage or order/pack. Each claim shows the reason group (PNR = product not received, PDD = different or defective, CS = cancelled purchase), the stage (claim = buyer x seller, dispute = ML mediation) and the seller available_actions with the mandatory ones and their due dates (summary.waiting_seller_action counts those with a mandatory action).',
                query: [
                    'status' => ['type' => 'string', 'enum' => ['opened', 'closed']],
                    'type' => ['type' => 'string', 'enum' => ['mediations', 'return', 'returns', 'fulfillment', 'ml_case', 'cancel_sale', 'cancel_purchase', 'change', 'service']],
                    'stage' => ['type' => 'string', 'enum' => ['claim', 'dispute', 'recontact', 'stale', 'none']],
                    'order_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$'],
                    'pack_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Exclusive with order_id.'],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 9899],
                ],
            ),
            'GET ' . self::BASE . '/claims/{claimId}' => self::read(
                'Reads one claim: status, type, stage, reason, resolution, the detail (what is wrong, who must act, due date), the seller available_actions (what mercadolivre_* claim writes will accept) and whether it affects the seller reputation. Read it before any claim write.',
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/claims/{claimId}/messages' => self::read(
                'Reads the messages exchanged in a claim (sender/receiver role, text, moderation, attachment metadata).',
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/claims/{claimId}/messages' => self::write(
                'Sends a message in a claim to the buyer (receiver_role=complainant, needs the send_message_to_complainant action, claim stage) or to the Mercado Livre mediator (receiver_role=mediator, send_message_to_mediator, dispute stage); 1 to 2000 characters, no attachments. Reads the claim and the messages before and after and answers before/after (also logged without tokens). Read GET /marketplace/integrations/mercadolivre/claims/{claimId} first.',
                fields: [
                    'receiver_role' => ['type' => 'string', 'enum' => ['complainant', 'mediator']],
                    'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
                ],
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
                required: ['receiver_role', 'text'],
            ),
            'GET ' . self::BASE . '/claims/{claimId}/evidences' => self::read(
                'Reads the shipping evidence already sent for a claim (receiver personal data is not returned) and whether the seller may still add one.',
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/claims/{claimId}/evidences' => self::write(
                'Sends proof that the seller shipped (type=shipping_evidence; shipping_method mail needs shipping_company_name + date_shipped; entrusted needs also destination_agency + receiver_name; personal_delivery; email needs receiver_email + date_shipped) or a shipping promise (type=handling_shipping_evidence + handling_date). Needs the add_shipping_evidence action, is refused during mediation and cannot be edited after it is sent: needs confirm=true. Attachments are names of files already uploaded to Mercado Livre. Receiver data is sent to Mercado Livre but never returned or logged. Answers before/after.',
                fields: [
                    'type' => ['type' => 'string', 'enum' => ['shipping_evidence', 'handling_shipping_evidence']],
                    'shipping_method' => ['type' => 'string', 'enum' => ['mail', 'entrusted', 'personal_delivery', 'email']],
                    'shipping_company_name' => ['type' => 'string', 'maxLength' => 200],
                    'destination_agency' => ['type' => 'string', 'maxLength' => 200],
                    'date_shipped' => ['type' => 'string', 'description' => 'yyyy-MM-dd or yyyy-MM-dd\'T\'HH:mm:ss.SSS-0300'],
                    'date_delivered' => ['type' => 'string'],
                    'handling_date' => ['type' => 'string', 'description' => 'Shipping promise date (type=handling_shipping_evidence).'],
                    'tracking_number' => ['type' => 'string', 'maxLength' => 200],
                    'receiver_name' => ['type' => 'string', 'maxLength' => 200],
                    'receiver_id' => ['type' => 'string', 'maxLength' => 200],
                    'receiver_email' => ['type' => 'string', 'maxLength' => 200],
                    'attachments' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{1,125}$']],
                    'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: the action cannot be undone.'],
                ],
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
                required: ['confirm'],
            ),
            'GET ' . self::BASE . '/claims/{claimId}/history' => self::read(
                'Reads who did what and when in a claim (actions-history) and its stage/status timeline.',
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/claims/{claimId}/resolutions' => self::read(
                'Reads what each side asked for (expected resolutions: refund, product, change_product, return_product, partial_refund and their status) and, when the seller may give one, the partial refund offers (percentages, amounts, recommendations and minimum restrictions). Read it before POST /marketplace/integrations/mercadolivre/claims/{claimId}/partial-refund.',
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/claims/{claimId}/return' => self::read(
                'Reads the return (devolução) linked to a claim: status, money status (retained/refunded/available), refund moment, shipments (status, tracking number, destination kind and city), items, the seller reviews and the return shipping cost; and whether the seller may review it (OK or failed).',
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
            ),
            'GET ' . self::BASE . '/claims/{claimId}/return/reasons' => self::read(
                'Lists the reasons (SRF2..SRF7) a seller may give for a failed return review; SRF2 and SRF4 need evidence.',
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/claims/{claimId}/return/review' => self::write(
                'Reviews a return that arrived. Without reason = OK (needs return_review_ok). With reason (from GET /marketplace/integrations/mercadolivre/claims/{claimId}/return/reasons) + message = failed review (needs return_review_fail; SRF2 and SRF4 need attachments already uploaded to Mercado Livre; file upload is not offered here). Needs confirm=true. Answers before/after (also logged).',
                fields: [
                    'reason' => ['type' => 'string', 'pattern' => '^[A-Z]{3}[0-9]{1,3}$', 'description' => 'Omit for an OK review (product arrived as expected). Otherwise a reason id of GET /marketplace/integrations/mercadolivre/claims/{claimId}/return/reasons.'],
                    'message' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 2000],
                    'attachments' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_.-]{1,125}$']],
                    'order_id' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Only for cart returns with several orders.'],
                    'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: the action cannot be undone.'],
                ],
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
                required: ['confirm'],
            ),
            'POST ' . self::BASE . '/claims/{claimId}/dispute' => self::write(
                'Asks Mercado Livre to mediate a claim; needs the open_dispute action. After it, messages go to the mediator. Answers before/after (also logged).',
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
            ),
            'POST ' . self::BASE . '/claims/{claimId}/refund' => self::write(
                'Refunds the buyer in full (POST .../expected-resolutions/refund) and closes the claim in the buyer favour; needs the refund action. Cannot be undone: needs confirm=true. Answers before/after (also logged).',
                fields: [
                    'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: the action cannot be undone.'],
                ],
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
                required: ['confirm'],
            ),
            'POST ' . self::BASE . '/claims/{claimId}/partial-refund' => self::write(
                'Offers the buyer a partial refund (POST .../expected-resolutions/partial-refund); needs the allow_partial_refund action and a percentage among the offers of GET /marketplace/integrations/mercadolivre/claims/{claimId}/resolutions (never 100, never below the minimum restriction). If the buyer accepts, the claim closes. Needs confirm=true. Answers before/after (also logged).',
                fields: [
                    'percentage' => ['type' => 'number', 'exclusiveMinimum' => 0, 'exclusiveMaximum' => 100],
                    'confirm' => ['type' => 'boolean', 'const' => true, 'description' => 'Must be true: the action cannot be undone.'],
                ],
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
                required: ['percentage', 'confirm'],
            ),
            'POST ' . self::BASE . '/claims/{claimId}/allow-return' => self::write(
                'Accepts the return of the product (POST .../expected-resolutions/allow-return): the buyer gets a return label and the refund follows the return shipping; needs the allow_return action. Answers before/after (also logged).',
                params: [
                    'claimId' => ['type' => 'string', 'pattern' => '^[1-9][0-9]{0,19}$', 'description' => 'Claim id (from GET /marketplace/integrations/mercadolivre/claims).', 'minLength' => 1],
                ],
            ),
        ];
    }
}
