<x-app-layout>
    <x-page title="Profile" subtitle="Your name, email and password.">
        <div class="max-w-2xl space-y-6">
            <div class="rounded-lg border border-sage bg-surface p-6 sm:p-8">
                <livewire:profile.update-profile-information-form />
            </div>

            <div class="rounded-lg border border-sage bg-surface p-6 sm:p-8">
                <livewire:profile.update-password-form />
            </div>
        </div>
    </x-page>
</x-app-layout>
