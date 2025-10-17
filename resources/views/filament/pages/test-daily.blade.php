<x-filament-panels::page
    x-data="{
        showModal: false,
        showFilters: @entangle('showFilters'),
        showHelp: false,
        showShortcuts: false,
        deals: [],
        stageName: '',
        currentDealIndex: 0,
        activeTab: 'info',
        
        openStage(stageLabel) {
            $wire.openStage(stageLabel).then(data => {
                this.deals = data.deals;
                this.stageName = data.stageName;
                this.currentDealIndex = 0;
                this.showModal = true;
                this.activeTab = 'info';
            });
        },
        
        nextDeal() {
            if (this.currentDealIndex < this.deals.length - 1) {
                this.currentDealIndex++;
            }
        },
        
        prevDeal() {
            if (this.currentDealIndex > 0) {
                this.currentDealIndex--;
            }
        },
        
        get currentDeal() {
            return this.deals[this.currentDealIndex] || {};
        },
        
        copyDealInfo(deal) {
            const info = `ID: ${deal.id}\nНазвание: ${deal.title}\nТелефон: ${deal.phone}\nEmail: ${deal.email}\nОтветственный: ${deal.responsible}\nИсточник: ${deal.source}`;
            navigator.clipboard.writeText(info).then(() => {
                alert('Информация скопирована в буфер обмена!');
            });
        }
    }"
    @keydown.window.escape="showModal = false; showFilters = false; showShortcuts = false"
    @keydown.window.n.prevent="showModal && nextDeal()"
    @keydown.window.l.prevent="showModal && prevDeal()"
    @keydown.window.f.prevent="showFilters = !showFilters"
    @keydown.window.e.prevent="$wire.exportExcel()"
    @keydown.window.shift./.prevent="showShortcuts = !showShortcuts"
>
    {{-- FAB кнопка экспорта (мобильные) --}}
    <button @click="$wire.exportExcel()"
            class="lg:hidden fixed bottom-4 right-4 w-14 h-14 bg-blue-600 text-white rounded-full shadow-lg flex items-center justify-center z-40 hover:bg-blue-700">
        📥
    </button>
</x-filament-panels::page>
