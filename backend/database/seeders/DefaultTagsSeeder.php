<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DefaultTagsSeeder extends Seeder
{
    public function run(User $user): void
    {
        $tree = [
            [
                'title' => 'Income',
                'emoji' => '💰',
                'role' => 'category',
                'children' => [
                    ['title' => 'Salary', 'emoji' => '💼', 'role' => 'category'],
                    ['title' => 'Freelance', 'emoji' => '🧑‍💻', 'role' => 'category'],
                    ['title' => 'Investments', 'emoji' => '📈', 'role' => 'category'],
                    ['title' => 'Gifts', 'emoji' => '🎁', 'role' => 'category'],
                    ['title' => 'Other income', 'emoji' => '➕', 'role' => 'category'],
                ],
            ],
            [
                'title' => 'Food & dining',
                'emoji' => '🍔',
                'role' => 'category',
                'children' => [
                    ['title' => 'Groceries', 'emoji' => '🛒', 'role' => 'category'],
                    ['title' => 'Restaurants', 'emoji' => '🍽️', 'role' => 'category'],
                    ['title' => 'Coffee', 'emoji' => '☕', 'role' => 'category'],
                    ['title' => 'Delivery', 'emoji' => '🛵', 'role' => 'category'],
                ],
            ],
            [
                'title' => 'Housing',
                'emoji' => '🏠',
                'role' => 'category',
                'children' => [
                    ['title' => 'Rent / mortgage', 'emoji' => '🔑', 'role' => 'category'],
                    ['title' => 'Utilities', 'emoji' => '💡', 'role' => 'category'],
                    ['title' => 'Internet', 'emoji' => '🌐', 'role' => 'category'],
                    ['title' => 'Home maintenance', 'emoji' => '🔧', 'role' => 'category'],
                ],
            ],
            [
                'title' => 'Transport',
                'emoji' => '🚗',
                'role' => 'category',
                'children' => [
                    ['title' => 'Fuel', 'emoji' => '⛽', 'role' => 'category'],
                    ['title' => 'Public transit', 'emoji' => '🚌', 'role' => 'category'],
                    ['title' => 'Taxi / ride-hail', 'emoji' => '🚕', 'role' => 'category'],
                    ['title' => 'Parking', 'emoji' => '🅿️', 'role' => 'category'],
                ],
            ],
            [
                'title' => 'Shopping',
                'emoji' => '🛍️',
                'role' => 'category',
                'children' => [
                    ['title' => 'Clothes', 'emoji' => '👕', 'role' => 'category'],
                    ['title' => 'Electronics', 'emoji' => '📱', 'role' => 'category'],
                    ['title' => 'Household', 'emoji' => '🧴', 'role' => 'category'],
                ],
            ],
            [
                'title' => 'Bills & subscriptions',
                'emoji' => '🧾',
                'role' => 'category',
                'children' => [
                    ['title' => 'Phone', 'emoji' => '📞', 'role' => 'category'],
                    ['title' => 'Streaming', 'emoji' => '📺', 'role' => 'category'],
                    ['title' => 'Software', 'emoji' => '💻', 'role' => 'category'],
                    ['title' => 'Insurance', 'emoji' => '🛡️', 'role' => 'category'],
                ],
            ],
            [
                'title' => 'Entertainment',
                'emoji' => '🎉',
                'role' => 'category',
                'children' => [
                    ['title' => 'Movies & events', 'emoji' => '🎬', 'role' => 'category'],
                    ['title' => 'Games', 'emoji' => '🎮', 'role' => 'category'],
                    ['title' => 'Hobbies', 'emoji' => '🎨', 'role' => 'category'],
                ],
            ],
            [
                'title' => 'Health',
                'emoji' => '❤️',
                'role' => 'category',
                'children' => [
                    ['title' => 'Pharmacy', 'emoji' => '💊', 'role' => 'category'],
                    ['title' => 'Doctor', 'emoji' => '🩺', 'role' => 'category'],
                    ['title' => 'Fitness', 'emoji' => '🏋️', 'role' => 'category'],
                ],
            ],
            [
                'title' => 'Personal',
                'emoji' => '👤',
                'role' => 'category',
                'children' => [
                    ['title' => 'Education', 'emoji' => '📚', 'role' => 'category'],
                    ['title' => 'Care', 'emoji' => '💇', 'role' => 'category'],
                    ['title' => 'Pets', 'emoji' => '🐾', 'role' => 'category'],
                ],
            ],
            [
                'title' => 'Travel',
                'emoji' => '✈️',
                'role' => 'category',
                'children' => [
                    ['title' => 'Flights', 'emoji' => '🛫', 'role' => 'category'],
                    ['title' => 'Hotels', 'emoji' => '🏨', 'role' => 'category'],
                    ['title' => 'Local transport', 'emoji' => '🗺️', 'role' => 'category'],
                ],
            ],
            [
                'title' => 'Other',
                'emoji' => '📦',
                'role' => 'category',
                'children' => [],
            ],
        ];

        // Starter accounts (cards, cash, savings): root tags without children, shown in Balances.
        $accounts = [
            ['title' => 'Card', 'emoji' => '💳', 'role' => 'account'],
            ['title' => 'Cash', 'emoji' => '💵', 'role' => 'account'],
            ['title' => 'Savings', 'emoji' => '🏦', 'role' => 'account'],
        ];

        foreach ($tree as $category) {
            $children = $category['children'] ?? [];
            unset($category['children']);

            $parent = $user->tags()->create($category);

            if ($children === []) {
                continue;
            }

            $user->tags()->createMany(
                array_map(
                    static fn (array $child) => [...$child, 'parent_id' => $parent->id],
                    $children,
                ),
            );
        }

        $user->tags()->createMany($accounts);
    }
}
