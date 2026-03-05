<?php

namespace PElastic;

class Document
{
    private string|int $id;
    private array $data;

    public function __construct(string|int $id, array $data = [])
    {
        $this->id = $id;
        $this->data = $data;
    }

    public function getId(): string|int
    {
        return $this->id;
    }

    public function getData(): array
    {
        return $this->data;
    }

    public function get(string $field, mixed $default = null): mixed
    {
        return $this->data[$field] ?? $default;
    }

    public function set(string $field, mixed $value): void
    {
        $this->data[$field] = $value;
    }
}
