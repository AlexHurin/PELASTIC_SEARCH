<?php

namespace PElastic\Analyzer;

/**
 * Built-in stopword dictionaries for English, Russian, and Ukrainian.
 */
class Stopwords
{
    private const LISTS = [
        'en' => [
            'the', 'and', 'for', 'are', 'but', 'not', 'you', 'all', 'can', 'had', 'her', 'was',
            'one', 'our', 'out', 'has', 'his', 'how', 'its', 'may', 'who', 'did', 'get', 'let',
            'this', 'that', 'with', 'from', 'they', 'been', 'have', 'were', 'what', 'when',
            'your', 'said', 'each', 'will', 'into', 'than', 'them', 'then', 'some', 'these',
            'would', 'about', 'which', 'their', 'there', 'could', 'other', 'being', 'where',
            'an', 'as', 'at', 'be', 'by', 'do', 'if', 'in', 'is', 'it', 'no', 'of', 'on', 'or', 'so', 'to', 'up', 'we',
        ],
        'ru' => [
            'и', 'в', 'во', 'не', 'что', 'он', 'на', 'я', 'с', 'со', 'как', 'а', 'то', 'все',
            'она', 'так', 'его', 'но', 'да', 'ты', 'к', 'у', 'же', 'вы', 'за', 'бы', 'по',
            'только', 'ее', 'мне', 'было', 'вот', 'от', 'меня', 'еще', 'нет', 'о', 'из',
            'ему', 'теперь', 'когда', 'даже', 'ну', 'вдруг', 'ли', 'если', 'уже', 'или',
            'ни', 'быть', 'был', 'него', 'до', 'вас', 'нибудь', 'опять', 'уж', 'вам', 'ведь',
            'там', 'потом', 'себя', 'ничего', 'ей', 'может', 'они', 'тут', 'где', 'есть',
            'надо', 'ней', 'для', 'мы', 'тебя', 'их', 'чем', 'была', 'сам', 'чтоб', 'без',
            'будто', 'чего', 'раз', 'тоже', 'себе', 'под', 'будет', 'ж', 'тогда', 'кто',
            'этот', 'того', 'потому', 'этого', 'какой', 'совсем', 'ним', 'здесь', 'этом',
            'один', 'почти', 'мой', 'тем', 'чтобы', 'нее', 'сейчас', 'были', 'куда', 'зачем',
            'всех', 'никогда', 'можно', 'при', 'наконец', 'два', 'об', 'другой', 'хоть',
            'после', 'над', 'больше', 'тот', 'через', 'эти', 'нас', 'про', 'всего', 'них',
            'какая', 'много', 'разве', 'три', 'эту', 'моя', 'впрочем', 'хорошо', 'свою',
            'этой', 'перед', 'иногда', 'лучше', 'чуть', 'том', 'нельзя', 'такой', 'им',
            'более', 'всегда', 'конечно', 'всю', 'между', 'это', 'как', 'так', 'при',
        ],
        'uk' => [
            'і', 'й', 'та', 'в', 'у', 'на', 'з', 'із', 'зі', 'до', 'від', 'за', 'по', 'при',
            'про', 'під', 'над', 'без', 'для', 'через', 'після', 'перед', 'між', 'не', 'ні',
            'що', 'як', 'але', 'або', 'чи', 'бо', 'щоби', 'щоб', 'якщо', 'коли', 'де', 'куди',
            'це', 'цей', 'ця', 'ці', 'того', 'цього', 'той', 'та', 'ті', 'він', 'вона', 'воно',
            'вони', 'ми', 'ви', 'ти', 'я', 'його', 'її', 'їх', 'нас', 'вас', 'мене', 'тебе',
            'собі', 'себе', 'свій', 'своя', 'своє', 'свої', 'мій', 'твій', 'наш', 'ваш',
            'був', 'була', 'було', 'були', 'буде', 'будуть', 'бути', 'є', 'вже', 'ще', 'тут',
            'там', 'так', 'ні', 'дуже', 'тільки', 'лише', 'навіть', 'також', 'теж', 'усі', 'всі',
            'весь', 'вся', 'все', 'який', 'яка', 'яке', 'які', 'хто', 'чим', 'чому', 'тоді',
        ],
    ];

    /**
     * Resolve stopword configuration into a fast lookup map (word => true).
     *
     * Supported inputs:
     * - false / [] : disabled
     * - true / 'auto' : EN + RU + UK
     * - 'en' / 'ru' / 'uk' : specific language
     * - ['en', 'ru'] : multiple languages or custom words
     *
     * @return array<string, true>
     */
    public static function resolve(bool|string|array $config): array
    {
        if ($config === false || $config === [] || $config === '') {
            return [];
        }

        if ($config === true || $config === 'auto') {
            $words = array_merge(self::LISTS['en'], self::LISTS['ru'], self::LISTS['uk']);
            return array_fill_keys($words, true);
        }

        if (is_string($config)) {
            $lang = strtolower(trim($config));
            if (isset(self::LISTS[$lang])) {
                return array_fill_keys(self::LISTS[$lang], true);
            }
            return [];
        }

        $result = [];
        foreach ($config as $item) {
            if (!is_string($item)) {
                continue;
            }
            $lower = mb_strtolower(trim($item), 'UTF-8');
            if ($lower === 'auto') {
                foreach (self::LISTS as $list) {
                    foreach ($list as $w) {
                        $result[$w] = true;
                    }
                }
            } elseif (isset(self::LISTS[$lower])) {
                foreach (self::LISTS[$lower] as $w) {
                    $result[$w] = true;
                }
            } elseif ($lower !== '') {
                $result[$lower] = true;
            }
        }

        return $result;
    }
}
