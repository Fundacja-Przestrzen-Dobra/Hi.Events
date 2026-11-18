<?php

namespace Tests\Unit\Validators\Rules;

use HiEvents\DomainObjects\Enums\QuestionBelongsTo;
use HiEvents\DomainObjects\Enums\QuestionTypeEnum;
use HiEvents\DomainObjects\QuestionDomainObject;
use HiEvents\Validators\Rules\OrderQuestionRule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class OrderQuestionRuleTest extends TestCase
{
    private function requiredOrderQuestion(): QuestionDomainObject
    {
        return (new QuestionDomainObject)
            ->setId(7)
            ->setBelongsTo(QuestionBelongsTo::ORDER->name)
            ->setType(QuestionTypeEnum::SINGLE_LINE_TEXT->name)
            ->setTitle('Imię drugiej osoby')
            ->setRequired(true)
            ->setIsHidden(false);
    }

    /**
     * @return string[]
     */
    private function messagesForEmptyAnswer(string $locale): array
    {
        app()->setLocale($locale);

        $validator = Validator::make(
            ['order' => ['questions' => [['question_id' => 7, 'response' => ['answer' => '']]]]],
            ['order.questions' => [new OrderQuestionRule(new Collection([$this->requiredOrderQuestion()]), new Collection)]],
        );

        $validator->passes();

        return $validator->errors()->get('order.questions.0.response.answer');
    }

    public function test_a_missing_answer_is_reported_through_the_translation_catalogue(): void
    {
        $this->assertSame(['This field is required.'], $this->messagesForEmptyAnswer('en'));
    }

    public function test_the_message_is_translated_on_a_polish_checkout(): void
    {
        $this->assertSame(['To pole jest wymagane.'], $this->messagesForEmptyAnswer('pl'));
    }
}
