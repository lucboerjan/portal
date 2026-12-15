<?php

namespace App\Filament\Resources\Finances\FinAccounts\Pages;

use App\Filament\Resources\Finances\FinAccounts\FinAccountResource;
use App\Models\FinTransactie;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Filament\Forms\Components\Radio;

class ListFinAccounts extends ListRecords
{
    protected static string $resource = FinAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),

            Action::make('interesten')
                ->label('Fiscaal overzicht intresten')
                ->icon(Heroicon::OutlinedBanknotes)
                ->modalWidth(Width::FourExtraLarge)
                ->modalSubmitAction(false)
                ->fillForm(fn(): array => [
                    'jaar' => FinTransactie::query()
                        ->selectRaw('MAX(YEAR(datum)) as jaar')
                        ->value('jaar') ?? now()->year,
                    'belastingplichtige' => 'couple',
                    'vrijstelling' => $this->vrijstelling(
                        FinTransactie::query()
                            ->selectRaw('MAX(YEAR(datum)) as jaar')
                            ->value('jaar') ?? now()->year
                    ),
                ])
                ->schema([
                    Grid::make(3)->schema([
                        Select::make('jaar')
                            ->label('Aangiftejaar')
                            ->live()
                            ->options(
                                FinTransactie::query()
                                    ->selectRaw('YEAR(datum) as jaar')
                                    ->distinct()
                                    ->orderByDesc('jaar')
                                    ->pluck('jaar', 'jaar')
                                    ->toArray()
                            )
                            ->afterStateUpdated(
                                fn($state, callable $set, Get $get) =>
                                $set(
                                    'vrijstelling',
                                    $this->vrijstelling(
                                        (int) $state,
                                        $get('belastingplichtige') ?? 'couple'
                                    )
                                )
                            )
                            ->required(),

                        Radio::make('belastingplichtige')
                            ->label('Type')
                            ->options([
                                'single' => 'Alleenstaande',
                                'couple' => 'Koppel',
                            ])
                            ->default('couple')
                            ->live()
                            ->afterStateUpdated(
                                fn($state, callable $set, Get $get) =>
                                $set(
                                    'vrijstelling',
                                    $this->vrijstelling(
                                        (int) $get('jaar'),
                                        $state
                                    )
                                )
                            ),

                        TextInput::make('vrijstelling')
                            ->label('Vrijstelling')
                            ->numeric()
                            ->prefix('€')
                            ->readOnly(),
                    ]),

                    TextEntry::make('overzicht')
                        ->label('Overzicht per rekening')
                        ->html()
                        ->state(function (Get $get): string {
                            if (! $get('jaar')) {
                                return '-';
                            }

                            $regels = $this->intrestQuery((int) $get('jaar'))
                                ->selectRaw('rekening_id, SUM(bedrag) as totaal')
                                ->groupBy('rekening_id')
                                ->with('rekening')
                                ->get();

                            if ($regels->isEmpty()) {
                                return 'Geen intresten gevonden.';
                            }

                            return $regels
                                ->map(fn($regel) => e($regel->rekening?->omschrijving)
                                    . ' : ' . $this->euro($regel->totaal))
                                ->implode('<br>');
                        }),

                    TextEntry::make('totaal')
                        ->label('Totaal ontvangen intresten')
                        ->state(fn(Get $get): string => $this->euro(
                            $get('jaar') ? $this->totaal((int) $get('jaar')) : 0
                        )),

                    TextEntry::make('belastbaar')
                        ->label('Bedrag voor aangifte')
                        ->state(fn(Get $get): string => $this->euro(
                            $get('jaar') ? $this->belastbaar((int) $get('jaar'), $get('vrijstelling')) : 0
                        )),

                    TextEntry::make('melding')
                        ->hiddenLabel()
                        ->state(function (Get $get): string {
                            if (! $get('jaar')) {
                                return '';
                            }

                            $belastbaar = $this->belastbaar((int) $get('jaar'), $get('vrijstelling'));

                            return $belastbaar > 0
                                ? '⚠ Op basis van de geregistreerde netto intresten lijkt '
                                . $this->euro($belastbaar) . ' belastbaar.'
                                : '✅ De ontvangen intresten vallen binnen de opgegeven vrijstelling.';
                        }),
                ]),
        ];
    }

    protected function intrestQuery(int $jaar): Builder
    {
        $van = Carbon::create($jaar, 1, 15)->startOfDay();
        $tot = Carbon::create($jaar + 1, 1, 14)->endOfDay();

        return FinTransactie::query()
            ->where('omschrijving', 'Intresten')
            ->whereBetween('datum', [$van, $tot]);
    }

    protected function totaal(int $jaar): float
    {
        return (float) $this->intrestQuery($jaar)->sum('bedrag');
    }

    protected function belastbaar(int $jaar, mixed $vrijstelling): float
    {
        return max(0, $this->totaal($jaar) - (float) $vrijstelling);
    }

    protected function euro(float|int|string|null $bedrag): string
    {
        return '€ ' . number_format((float) $bedrag, 2, ',', '.');
    }

    protected function vrijstelling(
        int $jaar,
        string $type = 'couple'
    ): float {
        return config(
            "fiscal.interest_exemption.$jaar.$type",
            2040
        );
    }
}
