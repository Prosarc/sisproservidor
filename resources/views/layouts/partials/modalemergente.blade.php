<style>
    .modal {
     width: 100%;
     height: 100%;
     background: rgba(0, 0, 0, 0.8);

     position: fixed; /* Fija el modal en la pantalla */
     top: 50%; /* Posiciona el centro del modal verticalmente en el 50% de la pantalla */
     left: 50%; /* Posiciona el centro del modal horizontalmente en el 50% de la pantalla */
     transform: translate(-50%, -50%); /* Mueve el modal hacia atrás para centrarlo */

     display: flex;
     align-items: center; /* Centra verticalmente */
     justify-content: center; /* Centra horizontalmente */

     animation: modal 1s 1s forwards;
     visibility: hidden;
     opacity: 0;
     z-index: 1;
     }

     .contenido {
         margin: auto;
         width: 600px; /* Ancho del contenido del modal */
         max-width: 500px; /* Ancho máximo del contenido */
         height: 620px;
         /*background: white;*/
         border-radius: 10px;
         padding: 5px; /* Agrega un poco de espacio interno */
         position: relative; /* Añade posicionamiento relativo */
         z-index: 2;
         display: flex;
         justify-content: center;
         align-items: center;
     }
     .contenido a{
        margin: -153px;
    border-bottom: solid 1px;
     }

     #cerrar {
         display: none;
         z-index: 1;
     }

     #cerrar + label {
         position: absolute;
         top: 10px;
         right: 10px;
         color: #fff;
         font-size: 25px;
         z-index: 3;
         height: 40px;
         width: 40px;
         line-height: 40px;
         border-radius: 50%;
         cursor: pointer;
         animation: modal 1s 1s forwards;
         visibility: hidden;
         opacity: 0;
     }

     #cerrar:checked + label,
     #cerrar:checked ~ .modal {
         display: none;
     }

     @keyframes modal {
         100% {
             visibility: visible;
             opacity: 1;
         }
     }
 </style>
 {{-- Modal --}}
<input type="checkbox" id="cerrar" style="display: none;">

<div class="modal" style="display: flex; justify-content: center; align-items: center; padding: 15px; box-sizing: border-box;">
    <div class="contenido" style="width: 100%; max-width: 1100px; max-height: 90vh; display: flex; justify-content: center; align-items: center;">
        <div class="modal-wrapper" style="position: relative; width: 100%; max-width: 100%; display: inline-block;">
            <label for="cerrar" id="btn-cerrar" style="position: absolute; top: 10px; right: 10px; z-index: 99; background: rgba(0, 0, 0, 0.7); color: #fff; width: 35px; height: 35px; border-radius: 50%; display: flex; justify-content: center; align-items: center; cursor: pointer; font-weight: bold; font-size: 18px; box-shadow: 0 2px 5px rgba(0,0,0,0.3);">X</label>
            <img src="/img/Comunicados/embalaje.png?v={{ time() }}" alt="Planifiquemos juntos el cierre de año 2026" style="width: 100%; height: auto; max-height: 90vh; object-fit: contain; display: block; border-radius: 8px;">
        </div>
    </div>
</div>

<style>
    #cerrar:checked ~ .modal {
        display: none !important;
    }
</style>
{{-- End Modal --}}
