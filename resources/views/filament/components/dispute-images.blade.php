{{--
    争议审核事件图片凭证：缩略图网格 + 点击放大的灯箱（含下载）。

    样式一律写成 inline style 而不是 Tailwind 类名——本项目没有自定义
    Filament 主题（不跑 Tailwind 构建），新写的类名不会被编译进样式表。
--}}
@php
    $images = \App\Support\DisputeAttachments::for($getRecord());
@endphp

@if (filled($images))
    <div
        x-data="{
            images: @js($images),
            current: null,
            show(index) { this.current = index },
            close() { this.current = null },
            prev() { this.current = (this.current + this.images.length - 1) % this.images.length },
            next() { this.current = (this.current + 1) % this.images.length },
        }"
    >
        <div style="display: flex; flex-wrap: wrap; gap: 0.5rem;">
            <template x-for="(image, index) in images" :key="index">
                <button
                    type="button"
                    x-on:click="show(index)"
                    :title="@js(__('admin.order_dispute_event.images_viewer.open'))"
                    style="padding: 0; border: 0; background: none; cursor: zoom-in; line-height: 0;"
                >
                    <img
                        :src="image.url"
                        :alt="image.name"
                        loading="lazy"
                        style="height: 7rem; width: 7rem; object-fit: cover; border-radius: 0.5rem; box-shadow: 0 0 0 1px rgba(0, 0, 0, 0.1);"
                    />
                </button>
            </template>
        </div>

        <dialog
            x-effect="if (current === null) { if ($el.open) $el.close() } else if (!$el.open) { $el.showModal() }"
            x-on:cancel.prevent="close()"
            x-on:keydown.arrow-left.prevent="prev()"
            x-on:keydown.arrow-right.prevent="next()"
            aria-label="{{ __('admin.order_dispute_event.fields.images') }}"
            style="position: fixed; inset: 0; box-sizing: border-box; width: 100%; height: 100%; max-width: none; max-height: none; margin: 0; padding: 0; border: 0; overflow: hidden; background: rgba(0, 0, 0, 0.9);"
        >
            <div
                style="width: 100%; height: 100%; display: grid; grid-template: auto minmax(0, 1fr) / minmax(0, 1fr);"
            >
                <div
                    style="display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: 0.75rem 1rem; color: #fff;"
                >
                    <span style="font-size: 0.875rem; opacity: 0.8;" x-text="`${current + 1} / ${images.length}`"></span>

                    <span style="display: flex; gap: 0.5rem;">
                        <a
                            :href="images[current]?.download"
                            style="padding: 0.375rem 0.75rem; border-radius: 0.5rem; background: rgba(255, 255, 255, 0.15); color: #fff; font-size: 0.875rem; text-decoration: none;"
                        >{{ __('admin.order_dispute_event.images_viewer.download') }}</a>

                        <button
                            type="button"
                            x-on:click="close()"
                            style="padding: 0.375rem 0.75rem; border: 0; border-radius: 0.5rem; background: rgba(255, 255, 255, 0.15); color: #fff; font-size: 0.875rem; cursor: pointer;"
                        >{{ __('admin.order_dispute_event.images_viewer.close') }}</button>
                    </span>
                </div>

                <div
                    x-on:click.self="close()"
                    style="display: flex; align-items: center; gap: 1rem; padding: 0 1rem 1.5rem; min-width: 0; min-height: 0;"
                >
                    <button
                        type="button"
                        x-show="images.length > 1"
                        x-on:click="prev()"
                        :aria-label="@js(__('admin.order_dispute_event.images_viewer.previous'))"
                        style="flex: none; width: 2.5rem; height: 2.5rem; border: 0; border-radius: 9999px; background: rgba(255, 255, 255, 0.15); color: #fff; font-size: 1.25rem; cursor: pointer;"
                    >&lsaquo;</button>

                    <div style="align-self: stretch; flex: 1; min-width: 0; display: grid; grid-template: minmax(0, 1fr) / minmax(0, 1fr);">
                        <img
                            :src="images[current]?.url"
                            :alt="images[current]?.name"
                            style="display: block; width: 100%; height: 100%; min-width: 0; min-height: 0; object-fit: contain;"
                        />
                    </div>

                    <button
                        type="button"
                        x-show="images.length > 1"
                        x-on:click="next()"
                        :aria-label="@js(__('admin.order_dispute_event.images_viewer.next'))"
                        style="flex: none; width: 2.5rem; height: 2.5rem; border: 0; border-radius: 9999px; background: rgba(255, 255, 255, 0.15); color: #fff; font-size: 1.25rem; cursor: pointer;"
                    >&rsaquo;</button>
                </div>
            </div>
        </dialog>
    </div>
@else
    <span style="color: rgb(113 113 122);">{{ __('admin.order_dispute_event.placeholders.none') }}</span>
@endif
